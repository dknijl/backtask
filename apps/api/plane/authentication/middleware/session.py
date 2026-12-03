# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

import time
from importlib import import_module

from django.conf import settings
from django.contrib.auth import SESSION_KEY
from django.http import JsonResponse
from django.contrib.sessions.backends.base import UpdateError
from django.contrib.sessions.exceptions import SessionInterrupted
from django.utils.cache import patch_vary_headers
from django.utils.deprecation import MiddlewareMixin
from django.utils.http import http_date

from rest_framework.exceptions import AuthenticationFailed

from plane.authentication.laravel_bridge import SessionAuthorityUnavailable
from plane.authentication.laravel_member import OAUTH_COOKIE_NAME, apply_member_cookie, authenticate_member_request
from plane.authentication.middleware.laravel_admin import (
    INSTANCE_PREFIX,
    authenticate_admin_request,
    uses_laravel_admin,
)


class SessionMiddleware(MiddlewareMixin):
    def __init__(self, get_response):
        super().__init__(get_response)
        engine = import_module(settings.SESSION_ENGINE)
        self.SessionStore = engine.SessionStore

    def process_request(self, request):
        request.plane_is_admin_path = request.path_info.startswith(INSTANCE_PREFIX)
        request.plane_member_pilot = not request.plane_is_admin_path and settings.PLANE_USER_AUTH_DRIVER == "laravel"
        if uses_laravel_admin(request):
            # Django expects request.session even when another authority owns the admin cookie.
            request.session = self.SessionStore()
            return
        if request.plane_member_pilot:
            cookie_name = OAUTH_COOKIE_NAME
        elif request.plane_is_admin_path:
            cookie_name = settings.ADMIN_SESSION_COOKIE_NAME
        else:
            cookie_name = settings.SESSION_COOKIE_NAME
        request.plane_session_cookie_name = cookie_name
        session_key = request.COOKIES.get(cookie_name)
        if request.plane_member_pilot and not request.path_info.startswith("/auth/"):
            session_key = None
        request.session = self.SessionStore(session_key)
        if session_key:
            if request.plane_member_pilot:
                valid = request.session.get("plane_realm") == "oauth-state" and SESSION_KEY not in request.session
            else:
                realm = "instance-admin" if request.plane_is_admin_path else "member"
                epoch = (
                    settings.PLANE_ADMIN_SESSION_EPOCH
                    if request.plane_is_admin_path
                    else settings.PLANE_USER_SESSION_EPOCH
                )
                stamped = request.session.get("plane_realm")
                valid = SESSION_KEY not in request.session or (
                    stamped in (realm, None)
                    and (not epoch or (stamped == realm and request.session.get("plane_epoch") == epoch))
                )
                valid = valid and stamped != "oauth-state"
            if not valid:
                # Detach the submitted key. It may belong to a different browser session or realm.
                request.session = self.SessionStore()

    def process_view(self, request, view_func, view_args, view_kwargs):
        if uses_laravel_admin(request):
            return authenticate_admin_request(request)
        if request.plane_member_pilot:
            path = request.path_info
            needs_user = path.startswith("/api/") and not path.startswith("/api/v1/")
            if needs_user or path in {
                "/auth/change-password/",
                "/auth/set-password/",
                "/auth/sign-out/",
                "/auth/spaces/sign-out/",
            }:
                try:
                    authenticate_member_request(request)
                except SessionAuthorityUnavailable as exc:
                    return JsonResponse({"detail": str(exc.detail)}, status=exc.status_code)
        return None

    def process_exception(self, request, exception):
        if isinstance(exception, (SessionAuthorityUnavailable, AuthenticationFailed)):
            return JsonResponse({"detail": str(exception.detail)}, status=exception.status_code)
        return None

    def process_response(self, request, response):
        """
        If request.session was modified, or if the configuration is to save the
        session every time, save the changes and set a session cookie or delete
        the session cookie if the session has been emptied.
        """
        if uses_laravel_admin(request):
            patch_vary_headers(response, ("Cookie",))
            return response
        if request.plane_member_pilot:
            apply_member_cookie(request, response)
            patch_vary_headers(response, ("Cookie",))
            if not request.path_info.startswith("/auth/"):
                return response
            if request.session.modified and not request.session.is_empty():
                request.session["plane_realm"] = "oauth-state"
        try:
            accessed = request.session.accessed
            modified = request.session.modified
            empty = request.session.is_empty()
        except AttributeError:
            return response
        # First check if we need to delete this cookie.
        # The session should be deleted only if the session is entirely empty.
        is_admin_path = request.plane_is_admin_path
        cookie_name = request.plane_session_cookie_name

        if cookie_name in request.COOKIES and empty:
            response.delete_cookie(
                cookie_name,
                path=settings.SESSION_COOKIE_PATH,
                domain=settings.SESSION_COOKIE_DOMAIN,
                samesite=settings.SESSION_COOKIE_SAMESITE,
            )
            patch_vary_headers(response, ("Cookie",))
        else:
            if accessed:
                patch_vary_headers(response, ("Cookie",))
            if (modified or settings.SESSION_SAVE_EVERY_REQUEST) and not empty:
                if request.session.get_expire_at_browser_close():
                    max_age = None
                    expires = None
                else:
                    # Use different max_age based on whether it's an admin cookie
                    if is_admin_path:
                        max_age = settings.ADMIN_SESSION_COOKIE_AGE
                    else:
                        max_age = request.session.get_expiry_age()

                    expires_time = time.time() + max_age
                    expires = http_date(expires_time)

                # Save the session data and refresh the client cookie.
                if response.status_code < 500:
                    try:
                        request.session.save()
                    except UpdateError:
                        raise SessionInterrupted(
                            "The request's session was deleted before the "
                            "request completed. The user may have logged "
                            "out in a concurrent request, for example."
                        )
                    response.set_cookie(
                        cookie_name,
                        request.session.session_key,
                        max_age=max_age,
                        expires=expires,
                        domain=settings.SESSION_COOKIE_DOMAIN,
                        path=settings.SESSION_COOKIE_PATH,
                        secure=settings.SESSION_COOKIE_SECURE or None,
                        httponly=settings.SESSION_COOKIE_HTTPONLY or None,
                        samesite=settings.SESSION_COOKIE_SAMESITE,
                    )
        return response
