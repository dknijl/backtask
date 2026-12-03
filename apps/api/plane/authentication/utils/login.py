# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

# Django imports
from django.contrib.auth import login, logout
from django.conf import settings

# Module imports
from plane.authentication.laravel_member import issue_member_session, revoke_member_session
from plane.utils.host import base_host
from plane.utils.ip_address import get_client_ip


def user_login(request, user, is_app=False, is_admin=False, is_space=False):
    if not is_admin and settings.PLANE_USER_AUTH_DRIVER == "laravel":
        issue_member_session(request, user)
        return
    login(request=request, user=user)
    request.session["plane_realm"] = "instance-admin" if is_admin else "member"
    request.session["plane_epoch"] = (
        settings.PLANE_ADMIN_SESSION_EPOCH if is_admin else settings.PLANE_USER_SESSION_EPOCH
    )

    # If is admin cookie set the custom age
    if is_admin:
        request.session.set_expiry(settings.ADMIN_SESSION_COOKIE_AGE)

    device_info = {
        "user_agent": request.META.get("HTTP_USER_AGENT", ""),
        "ip_address": get_client_ip(request=request),
        "domain": base_host(request=request, is_app=is_app, is_admin=is_admin, is_space=is_space),
    }
    request.session["device_info"] = device_info
    request.session.save()
    return


def user_logout(request):
    if settings.PLANE_USER_AUTH_DRIVER == "laravel":
        revoke_member_session(request)
    else:
        logout(request)
