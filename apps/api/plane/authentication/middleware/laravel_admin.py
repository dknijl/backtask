# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

from django.conf import settings
from django.contrib.auth.models import AnonymousUser
from django.http import JsonResponse

from plane.authentication.laravel_bridge import SessionAuthorityUnavailable, private_post, session_claims, valid_cookie
from plane.license.models import Instance, InstanceAdmin


INSTANCE_PREFIX = "/api/instances/"
COOKIE_NAME = "plane_admin_session"


def uses_laravel_admin(request):
    return settings.PLANE_ADMIN_AUTH_DRIVER == "laravel" and request.path_info.startswith(INSTANCE_PREFIX)


def session_user_id(cookie):
    if not valid_cookie(cookie):
        return None
    response = private_post("admin-session", cookie_name=COOKIE_NAME, cookie=cookie)
    claims = session_claims(response, "instance-admin")
    return claims[0] if claims else None


def authenticate_admin_request(request):
    """Supply the current instance admin to Django's existing views and permission checks."""
    route = request.path_info.removeprefix(INSTANCE_PREFIX)
    if route in {"admins/sign-in/", "admins/sign-out/", "admins/csrf/"}:
        return JsonResponse({"detail": "This route must be served by Laravel."}, status=503)
    if (not route and request.method in {"GET", "HEAD", "OPTIONS"}) or route in {
        "admins/sign-up/",
        "admins/sign-up-screen-visited/",
    }:
        return None
    try:
        user_id = session_user_id(request.COOKIES.get(COOKIE_NAME))
    except SessionAuthorityUnavailable:
        return JsonResponse({"detail": "Instance administrator authentication is unavailable."}, status=503)

    user = AnonymousUser()
    if user_id:
        # Read from the primary so a replica lag cannot extend an account's access.
        admin = (
            InstanceAdmin.objects.using("default")
            .filter(
                instance_id=Instance.objects.values("pk")[:1],
                user_id=user_id,
                user__is_active=True,
                user__is_bot=False,
                role__gte=15,
            )
            .select_related("user")
            .first()
        )
        if admin:
            user = admin.user
    request.user = request._cached_user = request._acached_user = user
    return None
