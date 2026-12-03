# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

import json
import time
from unittest.mock import Mock, patch
from uuid import uuid4

import pytest
import requests
from urllib3._collections import HTTPHeaderDict
from django.contrib.auth.hashers import check_password, make_password
from django.core.management import call_command, get_commands
from django.test import Client

from plane.authentication import credentials
from plane.authentication.laravel_member import credential_tag
from plane.app.views.user.base import UserEndpoint
from plane.db.models import Profile, User
from plane.license.models import Instance

pytestmark = [pytest.mark.contract, pytest.mark.django_db]


@pytest.fixture
def pilot(settings):
    settings.PLANE_USER_AUTH_DRIVER = "laravel"
    settings.PLANE_AUTH_BRIDGE_TOKEN = "operator-test"
    settings.PLANE_LARAVEL_URL = "http://laravel"
    settings.INSTALLED_APPS = ["plane.authentication.operator_commands", *settings.INSTALLED_APPS]
    settings.CACHES = {"default": {"BACKEND": "django.core.cache.backends.locmem.LocMemCache", "LOCATION": uuid4().hex}}
    settings.WEB_URL = settings.ADMIN_BASE_URL = "http://testserver"


def test_profile_save_does_not_restore_an_old_credential(create_user, pilot):
    stale = User.objects.get(pk=create_user.pk)
    User.objects.filter(pk=create_user.pk).update(
        password=make_password("updated"),
        is_password_autoset=True,
        email="verified-change@example.test",
        is_email_verified=True,
    )
    stale.first_name = "Updated profile"
    stale.save()
    create_user.refresh_from_db()
    assert create_user.check_password("updated")
    assert create_user.is_password_autoset
    assert create_user.email == "verified-change@example.test"
    assert create_user.is_email_verified
    assert create_user.first_name == "Updated profile"


@pytest.mark.parametrize("initial", [False, True], ids=["change", "set"])
def test_authenticated_password_form_forwards_proof_and_rotates_cookie(create_user, pilot, monkeypatch, initial):
    User.objects.filter(pk=create_user.pk).update(is_password_autoset=initial)
    strong = "long, NEW password phrase! 31."
    action = "set-password" if initial else "change-password"
    seen = []

    def send(session, request, **kwargs):
        operation = request.url.rsplit("/", 1)[-1]
        seen.append(operation)
        assert request.headers["Cookie"] == "plane_user_session=old"
        assert request.headers["Authorization"] == "Bearer operator-test"
        response = requests.Response()
        response.status_code = 200
        response._content = json.dumps(
            {
                "user_id": str(create_user.pk),
                "audience": "member",
                "expires_at": int(time.time()) + 900,
            }
        ).encode()
        if operation != "member-session":
            assert operation == "member-" + action
            assert json.loads(request.body) == {
                "new_password": strong,
                "old_password": None if initial else "test-password",
            }
            User.objects.filter(pk=create_user.pk).update(password=make_password(strong), is_password_autoset=False)
            response.raw = Mock(
                headers=HTTPHeaderDict(
                    {"Set-Cookie": "plane_user_session=fresh; HttpOnly; Path=/; Secure; SameSite=Lax"}
                )
            )
        return response

    monkeypatch.setattr(requests.Session, "send", send)
    client = Client()
    client.cookies["plane_user_session"] = "old"
    fields = {"password": strong} if initial else {"old_password": "test-password", "new_password": strong}
    reply = client.post(f"/auth/{action}/", fields | {"user_id": str(uuid4())})
    assert reply.status_code == 200
    assert reply.cookies["plane_user_session"].value == "fresh"
    assert reply.cookies["plane_user_session"]["secure"]
    assert seen == ["member-session", "member-" + action]
    create_user.refresh_from_db()
    assert check_password(strong, create_user.password) and not create_user.is_password_autoset


@pytest.mark.parametrize("command", ["reset_password", "changepassword"])
def test_cli_submits_verified_operator_reset_without_smtp(create_user, pilot, monkeypatch, command):
    strong = "unique! CLI replacement passphrase 421."
    bridge = Mock(return_value=Mock(status_code=204))
    monkeypatch.setattr(credentials, "private_post", bridge)
    monkeypatch.setattr("getpass.getpass", lambda _: strong)
    call_command(command, create_user.email)
    bridge.assert_called_once_with(
        "member-operator-password",
        body={"user_id": str(create_user.pk), "credential_tag": credential_tag(create_user), "password": strong},
        read_timeout=30,
    )


def test_first_admin_uses_private_verifier_in_atomic_bootstrap(pilot, monkeypatch):
    from django.utils import timezone

    instance = Instance.objects.create(
        instance_id="test", instance_name="Test", current_version="1", last_checked_at=timezone.now()
    )
    strong = "initial-admin passphrase! 4132"
    encoded = make_password(strong, salt="a" * 32)
    bridge = Mock(return_value=Mock(status_code=200, json=lambda: {"encoded": encoded}))
    monkeypatch.setattr(credentials, "private_post", bridge)
    response = Client(HTTP_USER_AGENT="Plane test").post(
        "/api/instances/admins/sign-up/", {"email": "new@plane.test", "password": strong, "first_name": "Admin"}
    )
    assert response.status_code == 302
    instance.refresh_from_db()
    assert instance.is_setup_done
    user = User.objects.get(email="new@plane.test")
    assert user.password == encoded
    assert check_password(strong, user.password)
    assert Profile.objects.filter(user=user).exists()
    bridge.assert_called_once_with("member-provision-verifier", body={"password": strong}, read_timeout=30)


def test_teardown_rolls_back_django_domain_updates_when_final_write_fails(create_user, pilot):
    from django.contrib.auth.models import AnonymousUser
    from django.test import RequestFactory
    from rest_framework.request import Request

    profile, _ = Profile.objects.get_or_create(user=create_user)
    profile.is_onboarded = True
    profile.save()
    request = Request(RequestFactory().delete("/api/users/me/"))
    request.user = create_user
    view = UserEndpoint()
    view.request = request
    with patch("django.db.models.query.QuerySet.update", side_effect=RuntimeError("write unavailable")):
        with pytest.raises(RuntimeError):
            view.deactivate(request)
    create_user.refresh_from_db()
    profile.refresh_from_db()
    assert create_user.is_active and create_user.check_password("test-password") and profile.is_onboarded
    with patch("plane.app.views.user.base.user_deactivation_email.delay"):
        request._request.session = Mock()
        assert view.deactivate(request).status_code == 204
    create_user.refresh_from_db()
    assert not create_user.is_active and not create_user.has_usable_password()
    assert isinstance(request._request.user, AnonymousUser)


def test_stock_createsuperuser_uses_private_hash_and_preserves_options(pilot, monkeypatch):
    password = "initial Strong operator! passphrase 4132."
    encoded = make_password(password, salt="c" * 32)
    bridge = Mock(return_value=Mock(status_code=200, json=lambda: {"encoded": encoded}))
    monkeypatch.setattr(credentials, "private_post", bridge)
    monkeypatch.setenv("DJANGO_SUPERUSER_PASSWORD", password)
    call_command("createsuperuser", email="operator@plane.test", username="operator", interactive=False)
    user = User.objects.get(email="operator@plane.test")
    assert user.is_superuser and user.is_staff and user.password == encoded
    bridge.assert_called_once_with("member-provision-verifier", body={"password": password}, read_timeout=30)


def test_stock_commands_still_use_django_when_default_driver_active(monkeypatch):
    assert get_commands()["changepassword"] == "django.contrib.auth"
    assert get_commands()["createsuperuser"] == "django.contrib.auth"
    monkeypatch.setenv("DJANGO_SUPERUSER_PASSWORD", "initial Strong operator! passphrase 4132.")
    call_command("createsuperuser", email="legacy@plane.test", username="legacy", interactive=False)
    monkeypatch.setattr("getpass.getpass", lambda **kwargs: "legacy Changed operator! passphrase 742.")
    call_command("changepassword", "legacy@plane.test")
    assert User.objects.get(email="legacy@plane.test").check_password("legacy Changed operator! passphrase 742.")


@pytest.mark.django_db(transaction=True)
def test_concurrent_first_admin_signup_commits_one_owner(pilot, monkeypatch, settings):
    from concurrent.futures import ThreadPoolExecutor
    from threading import Barrier

    from django.db import close_old_connections
    from django.utils import timezone

    from plane.license.models import InstanceAdmin

    settings.PLANE_ADMIN_AUTH_DRIVER = "laravel"
    instance = Instance.objects.create(instance_id="fresh", current_version="1", last_checked_at=timezone.now())
    barrier = Barrier(2)
    encoded = make_password("fixture")

    def provision(password):
        barrier.wait(timeout=15)
        return encoded

    monkeypatch.setattr("plane.license.api.views.admin.new_password_verifier", provision)

    def submit(index):
        close_old_connections()
        try:
            response = Client(HTTP_USER_AGENT="Bootstrap test", REMOTE_ADDR=f"127.0.0.{index}").post(
                "/api/instances/admins/sign-up/",
                {
                    "email": f"operator{index}@plane.test",
                    "password": "initial-operator strong phrase 14!",
                    "first_name": "Operator",
                },
            )
            assert response.status_code == 302
            return "ADMIN_ALREADY_EXIST" in response.url
        finally:
            close_old_connections()

    with ThreadPoolExecutor(max_workers=2) as pool:
        assert sorted(pool.map(submit, [1, 2])) == [False, True]
    instance.refresh_from_db()
    assert instance.is_setup_done
    owner = InstanceAdmin.objects.get(instance=instance)
    assert Profile.objects.filter(user=owner.user).exists()
    assert User.objects.filter(email__startswith="operator").count() == 1


def test_failed_first_admin_role_write_rolls_back_account_and_setup(pilot, monkeypatch, settings):
    from django.utils import timezone

    from plane.license.models import InstanceAdmin

    settings.PLANE_ADMIN_AUTH_DRIVER = "laravel"
    instance = Instance.objects.create(instance_id="fresh", current_version="1", last_checked_at=timezone.now())
    monkeypatch.setattr("plane.license.api.views.admin.new_password_verifier", lambda password: make_password(password))
    monkeypatch.setattr(InstanceAdmin.objects, "create", Mock(side_effect=RuntimeError("interrupted setup")))
    with pytest.raises(RuntimeError, match="interrupted setup"):
        Client(HTTP_USER_AGENT="Bootstrap test").post(
            "/api/instances/admins/sign-up/",
            {"email": "retry@plane.test", "password": "initial-operator strong phrase 14!", "first_name": "Operator"},
        )
    instance.refresh_from_db()
    assert not instance.is_setup_done and not InstanceAdmin.objects.filter(instance=instance).exists()
    assert not User.objects.filter(email="retry@plane.test").exists()
    assert not Profile.objects.filter(user__email="retry@plane.test").exists()
