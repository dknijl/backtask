# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

import hmac
import time
from http.cookies import CookieError, SimpleCookie

from django.conf import settings
from django.contrib.auth.models import AnonymousUser
from django.middleware.csrf import rotate_token
from django.views.decorators.debug import sensitive_variables
from rest_framework.exceptions import AuthenticationFailed

from plane.authentication.laravel_bridge import SessionAuthorityUnavailable, private_post, session_claims, valid_cookie
from plane.db.models import User


COOKIE_NAME = "plane_user_session"
OAUTH_COOKIE_NAME = "plane_oauth_state"


def credential_tag(user):
    version = f"{user.email}\0{user.password}".encode()
    return hmac.new(settings.PLANE_AUTH_BRIDGE_TOKEN.encode(), version, "sha256").hexdigest()


@sensitive_variables()
def check_member_password(user, password):
    if settings.PLANE_USER_AUTH_DRIVER != "laravel":
        return user.check_password(password)
    response = private_post("member-password", body={"user_id": str(user.pk), "password": password})
    if response.status_code not in (204, 401):
        raise SessionAuthorityUnavailable
    return response.status_code == 204


def authenticate_member_request(request):
    cookie = request.COOKIES.get(COOKIE_NAME)
    user = AnonymousUser()
    if valid_cookie(cookie):
        response = private_post("member-session", cookie_name=COOKIE_NAME, cookie=cookie)
        claims = session_claims(response, "member")
        if claims:
            user = User.objects.using("default").filter(pk=claims[0], is_active=True, is_bot=False).first() or user
    request.user = request._cached_user = request._acached_user = user


def issue_member_session(request, user):
    raw = getattr(request, "_request", request)
    verified = getattr(raw, "plane_verified_password", None)
    if verified and verified[0] != user.pk:
        raise AuthenticationFailed()
    tag = verified[1] if verified else credential_tag(user)
    response = private_post(
        "member-login",
        body={"user_id": str(user.pk), "credential_tag": tag},
        cookie_name=COOKIE_NAME,
        cookie=raw.COOKIES.get(COOKIE_NAME),
    )
    accept_member_session(raw, user, response)


def accept_member_session(raw, user, response):
    claims = session_claims(response, "member")
    if not claims:
        raise AuthenticationFailed()
    if claims[0] != user.pk:
        raise SessionAuthorityUnavailable
    values = response.raw.headers.getlist("Set-Cookie")
    cookies = SimpleCookie()
    if len(values) == 1:
        try:
            cookies.load(values[0])
        except CookieError as exc:
            raise SessionAuthorityUnavailable from exc
    cookie = cookies.get(COOKIE_NAME)
    if (
        len(cookies) != 1
        or not cookie
        or not valid_cookie(cookie.value)
        or cookie["path"] != "/"
        or not cookie["httponly"]
    ):
        raise SessionAuthorityUnavailable
    raw.plane_member_cookie = (cookie.value, claims[1], bool(cookie["secure"]))
    raw.session.flush()
    rotate_token(raw)
    raw.user = raw._cached_user = raw._acached_user = user


def revoke_member_session(request):
    raw = getattr(request, "_request", request)
    cookie = raw.COOKIES.get(COOKIE_NAME)
    if valid_cookie(cookie):
        response = private_post("member-logout", cookie_name=COOKIE_NAME, cookie=cookie)
        if response.status_code != 204:
            raise SessionAuthorityUnavailable
    forget_revoked_member_session(raw)


def forget_revoked_member_session(raw):
    raw.plane_member_cookie = None
    raw.session.flush()
    raw.user = raw._cached_user = raw._acached_user = AnonymousUser()


def apply_member_cookie(request, response):
    if not hasattr(request, "plane_member_cookie"):
        return
    if request.plane_member_cookie is None:
        response.delete_cookie(COOKIE_NAME, path="/", domain=settings.SESSION_COOKIE_DOMAIN, samesite="Lax")
    elif response.status_code < 400:
        value, expires_at, secure = request.plane_member_cookie
        response.set_cookie(
            COOKIE_NAME,
            value,
            max_age=max(0, expires_at - int(time.time())),
            path="/",
            domain=settings.SESSION_COOKIE_DOMAIN,
            secure=secure or settings.SESSION_COOKIE_SECURE,
            httponly=True,
            samesite="Lax",
        )
