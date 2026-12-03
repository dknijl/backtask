# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

from django.conf import settings
from django.views.decorators.debug import sensitive_variables
from rest_framework.exceptions import AuthenticationFailed

from plane.authentication.laravel_bridge import SessionAuthorityUnavailable, private_post
from plane.authentication.laravel_member import COOKIE_NAME


@sensitive_variables()
def change_email_request(action, request, email, **fields):
    response = private_post(
        f"member-email-{action}",
        cookie_name=COOKIE_NAME,
        cookie=request.COOKIES.get(COOKIE_NAME),
        body={"email": email, "queue_mail": settings.PLANE_AUTH_MAIL_DRIVER == "laravel", **fields},
    )
    if response.status_code == 401:
        raise AuthenticationFailed()
    if response.status_code not in (200, 202, 400):
        raise SessionAuthorityUnavailable
    try:
        data = response.json()
    except ValueError as exc:
        raise SessionAuthorityUnavailable from exc
    if not isinstance(data, (dict, list)):
        raise SessionAuthorityUnavailable
    if response.status_code == 202 and action == "issue" and settings.PLANE_AUTH_MAIL_DRIVER == "laravel":
        return {}
    field = "error" if response.status_code == 400 else ("code" if action == "issue" else "old_email")
    if not isinstance(data, dict) or not isinstance(data.get(field), str) or not data[field]:
        raise SessionAuthorityUnavailable
    return {field: data[field]}
