# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

import re

from django.conf import settings
from django.contrib.auth.hashers import make_password
from django.views.decorators.debug import sensitive_variables
from rest_framework.exceptions import AuthenticationFailed

from plane.authentication.laravel_bridge import SessionAuthorityUnavailable, private_post
from plane.authentication.laravel_member import COOKIE_NAME, accept_member_session, credential_tag

# Only the new Django-compatible verifier may cross the internal bootstrap handoff.
_PROVISIONED = re.compile(r"pbkdf2_sha256\$1000000\$[a-f0-9]{32}\$[A-Za-z0-9+/]{43}=")


@sensitive_variables()
def new_password_verifier(password):
    if settings.PLANE_USER_AUTH_DRIVER == "django":
        return make_password(password)
    response = private_post("member-provision-verifier", body={"password": password}, read_timeout=30)
    if response.status_code != 200:
        raise SessionAuthorityUnavailable
    try:
        data = response.json()
    except ValueError as exc:
        raise SessionAuthorityUnavailable from exc
    encoded = data.get("encoded") if isinstance(data, dict) else None
    if not isinstance(encoded, str) or not _PROVISIONED.fullmatch(encoded):
        raise SessionAuthorityUnavailable
    return encoded


@sensitive_variables()
def rotate_member_password(request, user, new_password, *, initial=False, old_password=None):
    """Return a public form error or attach the replacement member session."""
    raw = getattr(request, "_request", request)
    response = private_post(
        "member-set-password" if initial else "member-change-password",
        body={"new_password": new_password, "old_password": old_password},
        cookie_name=COOKIE_NAME,
        cookie=raw.COOKIES.get(COOKIE_NAME),
        read_timeout=30,
    )
    if response.status_code == 422:
        try:
            error = response.json()["error_message"]
        except (ValueError, TypeError, KeyError) as exc:
            raise SessionAuthorityUnavailable from exc
        if error not in ("PASSWORD_ALREADY_SET", "INCORRECT_OLD_PASSWORD", "INVALID_PASSWORD"):
            raise SessionAuthorityUnavailable
        return error
    if response.status_code == 401:
        raise AuthenticationFailed()
    accept_member_session(raw, user, response)
    user.refresh_from_db(using="default")
    return None


@sensitive_variables()
def operator_reset_password(user, password):
    response = private_post(
        "member-operator-password",
        body={"user_id": str(user.pk), "credential_tag": credential_tag(user), "password": password},
        read_timeout=30,
    )
    if response.status_code == 401:
        return False
    if response.status_code != 204:
        raise SessionAuthorityUnavailable
    return True
