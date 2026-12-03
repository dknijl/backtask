# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

import re
import time
from uuid import UUID

import requests
from django.conf import settings
from django.views.decorators.debug import sensitive_variables
from rest_framework.exceptions import APIException


class SessionAuthorityUnavailable(APIException):
    status_code = 503
    default_detail = "Session authentication is unavailable."


def valid_cookie(value):
    return bool(value and re.fullmatch(r"[A-Za-z0-9_%=.+/-]{1,4096}", value))


@sensitive_variables()
def private_post(endpoint, *, cookie_name=None, cookie=None, body=None, read_timeout=3):
    if not settings.PLANE_LARAVEL_URL or not settings.PLANE_AUTH_BRIDGE_TOKEN:
        raise SessionAuthorityUnavailable
    try:
        with requests.Session() as client:
            client.trust_env = False
            return client.post(
                settings.PLANE_LARAVEL_URL.rstrip("/") + "/internal/auth/" + endpoint,
                headers={"Authorization": f"Bearer {settings.PLANE_AUTH_BRIDGE_TOKEN}", "Accept": "application/json"},
                cookies={cookie_name: cookie} if cookie_name and valid_cookie(cookie) else {},
                json=body,
                timeout=(1, read_timeout),
                allow_redirects=False,
            )
    except requests.RequestException as exc:
        raise SessionAuthorityUnavailable from exc


def session_claims(response, audience):
    """Return (UUID, absolute expiry) for a valid session or None for an expired/revoked session."""
    if response.status_code == 401:
        return None
    if response.status_code != 200:
        raise SessionAuthorityUnavailable
    try:
        claims = response.json()
        if not isinstance(claims, dict) or claims.get("audience") != audience:
            raise SessionAuthorityUnavailable
        expires_at = claims.get("expires_at")
        if type(expires_at) is not int or not isinstance(claims.get("user_id"), str):
            raise SessionAuthorityUnavailable
        user_id = UUID(claims["user_id"])
        return (user_id, expires_at) if expires_at > time.time() else None
    except ValueError as exc:
        raise SessionAuthorityUnavailable from exc
