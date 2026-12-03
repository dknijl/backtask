# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

import hashlib
import hmac
import json
import time
from unittest.mock import Mock
from urllib.parse import parse_qs, urlsplit

import pytest
import requests
from django.test import Client
from django.contrib.auth.hashers import make_password
from django.utils import timezone
from urllib3._collections import HTTPHeaderDict

from plane.license.models import Instance
from plane.db.models import Account, Session, User


pytestmark = [pytest.mark.contract, pytest.mark.django_db]


@pytest.fixture
def member(settings, create_user, monkeypatch):
    settings.PLANE_USER_AUTH_DRIVER = "laravel"
    settings.PLANE_ADMIN_AUTH_DRIVER = "django"
    settings.PLANE_LARAVEL_URL = "http://laravel"
    settings.PLANE_AUTH_BRIDGE_TOKEN = "contract-token"
    settings.APP_BASE_URL = settings.SPACE_BASE_URL = "http://testserver"
    settings.CACHES = {"default": {"BACKEND": "django.core.cache.backends.locmem.LocMemCache"}}
    Instance.objects.create(
        instance_id="members",
        instance_name="Example",
        current_version="1",
        last_checked_at=timezone.now(),
        is_setup_done=True,
    )
    client = Client(enforce_csrf_checks=True, HTTP_USER_AGENT="Plane browser")
    calls = []
    version = f"{create_user.email}\0{create_user.password}".encode()
    tag = hmac.new(b"contract-token", version, hashlib.sha256).hexdigest()

    def send(session, request, **kwargs):
        operation = request.url.split("/")[-1]
        calls.append(operation)
        assert request.method == "POST"
        assert request.headers["Authorization"] == "Bearer contract-token"
        assert request.headers.get("Cookie") in (None, "plane_user_session=member%3D")
        response = requests.Response()
        response.status_code = 204
        response._content = b""
        if operation == "member-password":
            assert json.loads(request.body) == {"user_id": str(create_user.pk), "password": "test-password"}
        elif operation == "member-logout":
            assert request.headers["Cookie"] == "plane_user_session=member%3D"
        else:
            assert operation in ("member-login", "member-session")
            response.status_code = 200
            response._content = json.dumps(
                {"user_id": str(create_user.pk), "audience": "member", "expires_at": int(time.time()) + 3600}
            ).encode()
            if operation == "member-login":
                assert json.loads(request.body) == {"user_id": str(create_user.pk), "credential_tag": tag}
                response.raw = type(
                    "Raw",
                    (),
                    {
                        "headers": HTTPHeaderDict(
                            {"Set-Cookie": "plane_user_session=member%3D; Path=/; HttpOnly; SameSite=Lax"}
                        )
                    },
                )()
            else:
                assert request.headers["Cookie"] == "plane_user_session=member%3D"
        return response

    monkeypatch.setattr(requests.Session, "send", send)
    return client, calls


@pytest.mark.parametrize("prefix", ["/auth/", "/auth/spaces/"])
def test_real_password_form_sign_in_read_and_sign_out(member, create_user, prefix):
    client, calls = member
    csrf = client.get("/auth/get-csrf-token/").json()["csrf_token"]
    signed_in = client.post(
        prefix + "sign-in/",
        {
            "email": create_user.email,
            "password": "test-password",
            "next_path": "/example/",
            "csrfmiddlewaretoken": csrf,
        },
        HTTP_ORIGIN="http://testserver",
    )
    assert signed_in.status_code == 302
    assert "error_code" not in signed_in.url
    assert calls == ["member-password", "member-login"]
    cookie = signed_in.cookies["plane_user_session"]
    assert cookie.value == "member%3D"
    assert cookie["httponly"] and cookie["path"] == "/"
    assert "session-id" not in signed_in.cookies
    assert client.get("/api/users/me/").json()["id"] == str(create_user.pk)
    assert client.get("/api/instances/admins/me/").status_code in (401, 403)
    csrf = client.get("/auth/get-csrf-token/").json()["csrf_token"]
    signed_out = client.post(prefix + "sign-out/", {"csrfmiddlewaretoken": csrf}, HTTP_ORIGIN="http://testserver")
    assert signed_out.status_code == 302
    assert signed_out.cookies["plane_user_session"]["max-age"] == 0
    assert calls[-1] == "member-logout"
    assert client.get("/api/users/me/").status_code in (401, 403)


def test_legacy_cookie_and_missing_cookie_do_not_contact_laravel(member, create_user):
    client, calls = member
    client.force_login(create_user)
    assert client.get("/api/users/me/").status_code in (401, 403)
    assert calls == []


@pytest.mark.parametrize("provider", ["google", "github", "gitlab", "gitea"])
@pytest.mark.parametrize("surface", ["app", "space"])
def test_oauth_state_survives_registered_callback_and_cannot_authenticate_twice(
    member, create_user, monkeypatch, provider, surface
):
    client, calls = member
    prefix = "/auth/spaces/" if surface == "space" else "/auth/"
    callback = f"/auth/{provider}/callback/"
    evidence = []
    monkeypatch.setenv("IS_" + provider.upper() + "_ENABLED", "1")
    monkeypatch.setenv(provider.upper() + "_CLIENT_SECRET", "local-provider-secret")

    def private(endpoint, *, body, read_timeout):
        evidence.append(endpoint)
        assert body["config"]["enabled"] and body["config"]["client_secret"] == "local-provider-secret"
        assert body["redirect_uri"] == "http://testserver" + callback
        if endpoint == "oauth-start":
            assert body["surface"] == surface and body["next_path"] == "/example/"
            return Mock(
                status_code=200,
                json=lambda: {"url": "https://provider.example/authorize?state=test-state", "binding": "a" * 64},
            )
        assert body["binding"] == "a" * 64 and body["state"] == "test-state" and body["surface"] == "app"
        return Mock(
            status_code=200,
            json=lambda: {
                "surface": surface,
                "next_path": "/example/",
                "identity": {
                    "issuer": "https://provider.example/authorize",
                    "subject": "123",
                    "email": create_user.email,
                    "first_name": "",
                    "last_name": "",
                    "avatar": "",
                },
                "tokens": {"access_token": "local-access"},
            },
        )

    monkeypatch.setattr("plane.authentication.laravel_oauth.private_post", private)
    started = client.get(prefix + provider + "/", {"next_path": "/example/"})
    assert started.cookies["plane_oauth_state"]["httponly"] and started.cookies["plane_oauth_state"]["max-age"] == 600
    assert "plane_user_session" not in started.cookies and "local-provider-secret" not in started.url
    finished = client.get(callback, {"state": "test-state", "code": "test-code"})
    assert finished.status_code == 302 and "error_code" not in finished.url and "local-access" not in finished.url
    if surface == "space":
        assert urlsplit(finished.url).path == "/spaces/example/"
    elif provider == "gitea":
        assert urlsplit(finished.url).path == "/example/"
    else:
        assert parse_qs(urlsplit(finished.url).query) == {"next_path": ["/example/"]}
    assert finished.cookies["plane_user_session"].value == "member%3D"
    assert Account.objects.get(provider=provider, provider_account_id="123").user_id == create_user.pk
    assert "error_code" in client.get(callback, {"state": "test-state", "code": "test-code"}).url
    assert evidence == ["oauth-start", "oauth-callback"]
    assert calls.count("member-login") == 1


def test_oauth_subject_cannot_link_different_mailbox(member, create_user, monkeypatch):
    client, calls = member
    Account.objects.create(user=create_user, provider="google", provider_account_id="123", access_token="existing")
    incoming = "different@plane.test"
    replies = [
        {"url": "https://provider.example/authorize", "binding": "b" * 64},
        {
            "surface": "app",
            "next_path": "",
            "identity": {
                "issuer": "https://provider.example/authorize",
                "subject": "123",
                "email": incoming,
                "first_name": "",
                "last_name": "",
                "avatar": "",
            },
            "tokens": {"access_token": "new"},
        },
    ]
    monkeypatch.setattr(
        "plane.authentication.laravel_oauth.private_post",
        lambda *a, **kw: Mock(status_code=200, json=lambda: replies.pop(0)),
    )
    client.get("/auth/google/")
    result = client.get("/auth/google/callback/", {"state": "test-state", "code": "test-code"})
    assert "GOOGLE_OAUTH_PROVIDER_ERROR" in result.url and "plane_user_session" not in result.cookies
    assert not calls and not User.objects.filter(email=incoming).exists()
    assert Account.objects.get(provider="google", provider_account_id="123").access_token == "existing"


def test_password_rotated_during_verification_is_not_restored(member, create_user, monkeypatch):
    client, calls = member
    original_send = requests.Session.send

    def rotate_after_check(session, request, **kwargs):
        response = original_send(session, request, **kwargs)
        if request.url.endswith("/member-password"):
            User.objects.filter(pk=create_user.pk).update(password=make_password("rotated-password"))
        return response

    monkeypatch.setattr(requests.Session, "send", rotate_after_check)
    csrf = client.get("/auth/get-csrf-token/").json()["csrf_token"]
    response = client.post(
        "/auth/sign-in/",
        {"email": create_user.email, "password": "test-password", "csrfmiddlewaretoken": csrf},
        HTTP_ORIGIN="http://testserver",
    )
    assert "error_code" in response.url
    assert "plane_user_session" not in response.cookies
    create_user.refresh_from_db()
    assert create_user.check_password("rotated-password")
    assert calls == ["member-password"]


def test_member_dependency_outage_and_external_api_isolation(member, api_token, monkeypatch):
    client, _ = member

    def unavailable(*args, **kwargs):
        raise requests.ConnectionError()

    monkeypatch.setattr(requests.Session, "send", unavailable)
    client.cookies["plane_user_session"] = "opaque"
    assert client.get("/api/users/me/").status_code == 503
    assert client.get("/api/v1/users/me/", HTTP_X_API_KEY=api_token.token).status_code == 200
    csrf = client.get("/auth/get-csrf-token/").json()["csrf_token"]
    result = client.post(
        "/auth/sign-in/",
        {"email": api_token.user.email, "password": "test-password", "csrfmiddlewaretoken": csrf},
        HTTP_ORIGIN="http://testserver",
    )
    assert result.status_code == 503


@pytest.mark.parametrize(
    "cookie,realm,epoch_setting,url",
    [
        ("session-id", "member", "PLANE_USER_SESSION_EPOCH", "/api/users/me/"),
        ("admin-session-id", "instance-admin", "PLANE_ADMIN_SESSION_EPOCH", "/api/instances/admins/me/"),
    ],
)
def test_django_rollback_epoch_rejects_old_and_cross_realm_sessions(
    settings, member, create_user, cookie, realm, epoch_setting, url
):
    from plane.license.models import InstanceAdmin

    settings.PLANE_USER_AUTH_DRIVER = settings.PLANE_ADMIN_AUTH_DRIVER = "django"
    setattr(settings, epoch_setting, "restored")
    InstanceAdmin.objects.create(instance=Instance.objects.first(), user=create_user)
    client = Client()
    client.force_login(create_user)
    session = client.session
    for stamped, epoch, accepted in [
        (None, None, False),
        (realm, "previous", False),
        ("other", "restored", False),
        (realm, "restored", True),
    ]:
        session["plane_realm"] = stamped
        session["plane_epoch"] = epoch
        session.save()
        client.cookies[cookie] = session.session_key
        assert (client.get(url).status_code == 200) == accepted
        assert Session.objects.filter(session_key=session.session_key).exists()


@pytest.mark.django_db(transaction=True)
def test_concurrent_verified_callbacks_share_one_new_account(settings, monkeypatch):
    from concurrent.futures import ThreadPoolExecutor
    from threading import Barrier

    from django.db import close_old_connections
    from django.test import RequestFactory

    from plane.authentication.laravel_oauth import VerifiedOAuthAccount
    from plane.db.models import Profile, UserNotificationPreference

    settings.PLANE_USER_AUTH_DRIVER = "laravel"
    settings.CACHES = {"default": {"BACKEND": "django.core.cache.backends.locmem.LocMemCache"}}
    competing = Barrier(2)
    encoded = make_password("fixture")

    def provision(password):
        competing.wait(timeout=10)
        return encoded

    monkeypatch.setattr("plane.authentication.adapter.base.new_password_verifier", provision)
    email = "simultaneous@plane.test"

    def authenticated(index):
        close_old_connections()
        try:
            request = RequestFactory().get("/auth/google/callback/", HTTP_USER_AGENT="Offline test")
            account = VerifiedOAuthAccount(
                request,
                "google",
                "app",
                {
                    "email": email,
                    "subject": "concurrent",
                    "issuer": "https://provider.example/auth",
                    "first_name": "Member",
                    "last_name": "",
                    "avatar": "",
                },
                {"access_token": f"local-token-{index}"},
            )
            return account.complete().pk
        finally:
            close_old_connections()

    with ThreadPoolExecutor(max_workers=2) as pool:
        first, second = pool.map(authenticated, [1, 2])
    assert first == second == User.objects.get(email=email).pk
    assert Profile.objects.filter(user_id=first).count() == 1
    assert UserNotificationPreference.objects.filter(user_id=first).count() == 1
    assert Account.objects.get(provider="google", provider_account_id="concurrent").user_id == first
