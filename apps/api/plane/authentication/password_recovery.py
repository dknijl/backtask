# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

import re

from django.conf import settings
from kombu.exceptions import OperationalError
from django.contrib.auth.tokens import PasswordResetTokenGenerator
from django.utils.encoding import smart_bytes
from django.utils.http import urlsafe_base64_encode
from django.views.decorators.debug import sensitive_variables

from plane.authentication.auth_mail import AuthMailUnavailable, send_password_reset
from plane.authentication.laravel_bridge import SessionAuthorityUnavailable, private_post
from plane.authentication.utils.password import is_password_strong


@sensitive_variables()
def generate_password_token(user, *, mail_site=None):
    uidb64 = urlsafe_base64_encode(smart_bytes(user.id))
    if settings.PLANE_USER_AUTH_DRIVER == "django":
        return uidb64, PasswordResetTokenGenerator().make_token(user)

    body = {"user_id": str(user.id), "email": user.email}
    if mail_site is not None:
        body["mail_site"] = mail_site
    response = private_post("member-reset-issue", body=body)
    if response.status_code in (401, 429) or (mail_site is not None and response.status_code == 202):
        # The account is ineligible, or a message was already durably queued.
        return uidb64, None
    if response.status_code != 200 or mail_site is not None:
        raise SessionAuthorityUnavailable
    try:
        payload = response.json()
    except ValueError as exc:
        raise SessionAuthorityUnavailable from exc
    token = payload.get("token") if isinstance(payload, dict) else None
    if not isinstance(token, str) or not re.fullmatch(r"[a-f0-9]{64}", token):
        raise SessionAuthorityUnavailable
    return uidb64, token


@sensitive_variables()
def send_recovery_link(user, site):
    laravel = settings.PLANE_USER_AUTH_DRIVER == "laravel"
    queue_at_issue = laravel and settings.PLANE_AUTH_MAIL_DRIVER == "laravel"
    uidb64, token = generate_password_token(user, mail_site=site if queue_at_issue else None)
    if token is None:
        return
    try:
        send_password_reset(user.first_name, user.email, uidb64, token, site)
    except (OperationalError, OSError) as exc:
        # A failed or ambiguous broker publish leaves the same token available on retry.
        raise AuthMailUnavailable from exc
    if laravel:
        if not _token_accepted("member-reset-queued", user, token):
            raise SessionAuthorityUnavailable


@sensitive_variables()
def _token_accepted(endpoint, user, token, **fields):
    options = {"read_timeout": 30} if endpoint == "member-reset-consume" else {}
    result = private_post(endpoint, body={"user_id": str(user.id), "token": token, **fields}, **options)
    if result.status_code == 401:
        return False
    if result.status_code != 204:
        raise SessionAuthorityUnavailable
    return True


@sensitive_variables()
def reset_password_error(user, token, password):
    """Return the public form error, or commit the reset through the selected authority."""
    laravel = settings.PLANE_USER_AUTH_DRIVER == "laravel"
    if laravel:
        valid = _token_accepted("member-reset-check", user, token)
    else:
        valid = PasswordResetTokenGenerator().check_token(user, token)
    if not valid:
        return "INVALID_PASSWORD_TOKEN"
    if not password:
        return "INVALID_PASSWORD"
    if not is_password_strong(password):
        return "PASSWORD_TOO_WEAK"

    if laravel:
        if not _token_accepted("member-reset-consume", user, token, password=password):
            return "INVALID_PASSWORD_TOKEN"
    else:
        user.set_password(password)
        user.is_password_autoset = False
        user.is_email_verified = True
        user.save()
    return None
