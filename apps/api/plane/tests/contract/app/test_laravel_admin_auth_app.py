# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

import pytest
from django.test import Client
from django.utils import timezone

from plane.authentication.middleware import laravel_admin
from plane.license.models import Instance, InstanceAdmin


pytestmark = [pytest.mark.contract, pytest.mark.django_db]


@pytest.fixture
def pilot(settings):
    settings.PLANE_ADMIN_AUTH_DRIVER = "laravel"
    settings.ADMIN_BASE_URL = "http://testserver"
    settings.CACHES = {"default": {"BACKEND": "django.core.cache.backends.locmem.LocMemCache"}}
    return Client(enforce_csrf_checks=True)


@pytest.fixture
def instance():
    return Instance.objects.create(
        instance_id="pilot", instance_name="Example", current_version="1", last_checked_at=timezone.now()
    )


def test_admin_can_save_and_loses_access_on_revocation(pilot, instance, create_user, monkeypatch):
    grant = InstanceAdmin.objects.create(user=create_user, instance=instance)
    monkeypatch.setattr(laravel_admin, "session_user_id", lambda cookie: create_user.pk if cookie == "opaque" else None)
    pilot.cookies[laravel_admin.COOKIE_NAME] = "opaque"
    assert pilot.get("/api/instances/admins/me/").json()["id"] == str(create_user.pk)
    assert pilot.get("/api/instances/admins/session/").json()["is_authenticated"] is True
    # The admin guard cannot open the Web session or authorize a write from another origin.
    assert pilot.get("/api/users/me/").status_code in (401, 403)
    update = {"instance_name": "Updated"}
    assert (
        pilot.patch(
            "/api/instances/", update, content_type="application/json", HTTP_ORIGIN="https://other.invalid"
        ).status_code
        == 403
    )
    instance.refresh_from_db()
    assert instance.instance_name == "Example"
    assert (
        pilot.patch(
            "/api/instances/", update, content_type="application/json", HTTP_ORIGIN="http://testserver"
        ).status_code
        == 200
    )
    instance.refresh_from_db()
    assert instance.instance_name == "Updated"
    assert pilot.delete(f"/api/instances/admins/{grant.pk}/", HTTP_ORIGIN="http://testserver").status_code == 204
    assert pilot.get("/api/instances/admins/session/").json() == {"is_authenticated": False}
    assert pilot.get("/api/instances/workspaces/").status_code in (401, 403)


def test_pilot_skips_introspection_for_public_info_and_ignores_legacy_sessions(
    pilot, instance, create_user, monkeypatch, settings
):
    def unavailable(cookie):
        raise laravel_admin.SessionAuthorityUnavailable

    InstanceAdmin.objects.create(user=create_user, instance=instance)
    pilot.force_login(create_user)
    pilot.cookies[settings.ADMIN_SESSION_COOKIE_NAME] = pilot.cookies[settings.SESSION_COOKIE_NAME].value
    pilot.cookies[laravel_admin.COOKIE_NAME] = "opaque"
    with monkeypatch.context() as bridge:
        bridge.setattr(laravel_admin, "session_user_id", unavailable)
        assert pilot.get("/api/users/me/").json()["id"] == str(create_user.pk)
        assert pilot.get("/api/instances/").json()["instance"]["id"] == str(instance.pk)
        assert pilot.get("/api/instances/admins/me/").status_code == 503
    del pilot.cookies[laravel_admin.COOKIE_NAME]
    assert pilot.get("/api/instances/admins/me/").status_code in (401, 403)


def test_first_setup_requires_django_csrf_and_returns_to_admin_sign_in(pilot, instance):
    signup = "/api/instances/admins/sign-up/"
    form = {"email": "new-admin@example.test", "first_name": "Admin", "password": "Suitable-Setup-Example-982$"}
    refusal = pilot.post(signup, form)
    assert "csrf_failure.html" in [template.name for template in refusal.templates]
    assert not InstanceAdmin.objects.filter(instance=instance).exists()
    form["csrfmiddlewaretoken"] = pilot.get("/auth/get-csrf-token/").json()["csrf_token"]
    response = pilot.post(signup, form, HTTP_ORIGIN="http://testserver")
    assert response.status_code == 302
    assert response.url == "http://testserver/god-mode/"
    assert "admin-session-id" not in response.cookies
    instance.refresh_from_db()
    assert instance.is_setup_done
    assert InstanceAdmin.objects.filter(instance=instance, user__email=form["email"]).count() == 1
    assert pilot.get("/api/instances/admins/session/").json() == {"is_authenticated": False}
