# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

import json
import time
from uuid import uuid4

import pytest
import requests
from django.test import Client


@pytest.fixture(autouse=True)
def local_cache(settings):
    settings.CACHES = {"default": {"BACKEND": "django.core.cache.backends.locmem.LocMemCache"}}


@pytest.fixture
def admin(settings):
    settings.PLANE_ADMIN_AUTH_DRIVER = "laravel"
    settings.PLANE_LARAVEL_URL = "http://laravel:8080"
    settings.PLANE_AUTH_BRIDGE_TOKEN = "private-service-token"
    client = Client()
    client.cookies["plane_admin_session"] = "opaque%3D"
    client.cookies["admin-session-id"] = "old-admin"
    client.cookies["session-id"] = "member"
    return client


def respond(monkeypatch, status=200, payload=None):
    def send(session, request, **kwargs):
        assert request.method == "POST"
        assert request.url == "http://laravel:8080/internal/auth/admin-session"
        assert request.headers["Authorization"] == "Bearer private-service-token"
        assert request.headers["Cookie"] == "plane_admin_session=opaque%3D"
        assert not kwargs["allow_redirects"]
        assert not session.trust_env
        response = requests.Response()
        response.status_code = status
        response._content = json.dumps(payload).encode()
        return response

    monkeypatch.setattr(requests.Session, "send", send)


@pytest.mark.unit
def test_legacy_admin_csrf_contract(settings):
    settings.PLANE_ADMIN_AUTH_DRIVER = "django"
    response = Client().get("/api/instances/admins/csrf/")
    assert response.status_code == 200
    assert response.json()["csrf_token"]
    assert settings.CSRF_COOKIE_NAME in response.cookies


@pytest.mark.unit
@pytest.mark.parametrize("status", [200, 302, 403, 500])
def test_untrusted_or_unavailable_authority_returns_unavailable(admin, monkeypatch, status):
    respond(monkeypatch, status, {"wrong": "shape"})
    response = admin.get("/api/instances/admins/session/")
    assert response.status_code == 503


@pytest.mark.unit
@pytest.mark.parametrize(
    "claims",
    [
        {"audience": "web"},
        {"user_id": "invalid"},
        {"expires_at": "2000000000"},
    ],
)
def test_invalid_claims_return_unavailable(admin, monkeypatch, claims):
    payload = {"user_id": str(uuid4()), "audience": "instance-admin", "expires_at": int(time.time()) + 3600}
    respond(monkeypatch, payload=payload | claims)
    assert admin.get("/api/instances/admins/me/").status_code == 503


@pytest.mark.unit
def test_connection_failure_returns_unavailable(admin, monkeypatch):
    def timeout(*args, **kwargs):
        raise requests.Timeout()

    monkeypatch.setattr(requests.Session, "send", timeout)
    assert admin.get("/api/instances/admins/me/").status_code == 503


@pytest.mark.unit
def test_unauthenticated_and_expired_sessions_report_signed_out(admin, monkeypatch):
    respond(monkeypatch, 401)
    assert admin.get("/api/instances/admins/session/").json() == {"is_authenticated": False}
    respond(monkeypatch, payload={"user_id": str(uuid4()), "audience": "instance-admin", "expires_at": 1})
    assert admin.get("/api/instances/admins/session/").json() == {"is_authenticated": False}
    del admin.cookies["plane_admin_session"]
    assert admin.get("/api/instances/admins/session/").json() == {"is_authenticated": False}


@pytest.mark.unit
@pytest.mark.parametrize("action", ["sign-in", "sign-out"])
def test_legacy_session_endpoints_are_disabled_in_pilot(admin, action):
    response = admin.post(f"/api/instances/admins/{action}/")
    assert response.status_code == 503
    assert "admin-session-id" not in response.cookies
