# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

from types import SimpleNamespace
from unittest.mock import Mock, call
from uuid import uuid4

import pytest
from django.test import Client
from django.utils.http import urlsafe_base64_encode

from plane.authentication import password_recovery
from plane.authentication.views.app import password_management as web
from plane.authentication.views.space import password_management as space


@pytest.fixture(params=[(web, "/auth/"), (space, "/auth/spaces/")], ids=["web", "space"])
def recovery(request, monkeypatch, settings):
    module, prefix = request.param
    settings.PLANE_USER_AUTH_DRIVER = "laravel"
    settings.PLANE_AUTH_MAIL_DRIVER = "celery"
    settings.WEB_URL = "http://plane.test"
    settings.CACHES = {"default": {"BACKEND": "django.core.cache.backends.locmem.LocMemCache", "LOCATION": uuid4().hex}}
    user = SimpleNamespace(id=uuid4(), email="member@plane.test", first_name="Member")
    monkeypatch.setattr(module.User.objects, "get", lambda **kwargs: user)
    monkeypatch.setattr(module.User.objects, "filter", lambda **kwargs: SimpleNamespace(first=lambda: user))
    monkeypatch.setattr(module.Instance.objects, "first", lambda: SimpleNamespace(is_setup_done=True))
    monkeypatch.setattr(module, "get_configuration_value", lambda entries: ["mail"] * len(entries))
    delivery = Mock()
    monkeypatch.setattr(password_recovery, "send_password_reset", delivery)
    bridge = Mock()
    monkeypatch.setattr(password_recovery, "private_post", bridge)
    return SimpleNamespace(user=user, prefix=prefix, delivery=delivery, bridge=bridge, client=Client())


@pytest.mark.unit
def test_public_recovery_entries_use_the_same_emailed_token_and_django_strength_policy(recovery):
    token = "3a" * 32
    recovery.bridge.side_effect = [Mock(status_code=200, json=lambda: {"token": token}), Mock(status_code=204)]
    user = recovery.user
    response = recovery.client.post(recovery.prefix + "forgot-password/", {"email": user.email})
    assert response.status_code == 200
    assert response.json() == {"message": "Check your email to reset your password"}
    assert recovery.bridge.call_args_list == [
        call("member-reset-issue", body={"user_id": str(user.id), "email": user.email}),
        call("member-reset-queued", body={"user_id": str(user.id), "token": token}),
    ]
    uidb64 = urlsafe_base64_encode(str(user.id).encode())
    assert recovery.delivery.call_args.args[:4] == (user.first_name, user.email, uidb64, token)
    reset_path = recovery.prefix + f"reset-password/{uidb64}/{token}/"

    recovery.bridge.reset_mock(side_effect=True)
    recovery.bridge.return_value = Mock(status_code=204)
    weak = recovery.client.post(reset_path, {"password": "weak"})
    assert weak.status_code == 302
    assert "error_message=PASSWORD_TOO_WEAK" in weak.url
    claim = {"user_id": str(user.id), "token": token}
    recovery.bridge.assert_called_once_with("member-reset-check", body=claim)

    recovery.bridge.reset_mock()
    new_password = "multiple-Safe-passphrase-words.43!"
    success = recovery.client.post(reset_path, {"password": new_password})
    assert success.status_code == 302
    assert "error_" not in success.url
    assert recovery.bridge.call_args_list == [
        call("member-reset-check", body=claim),
        call("member-reset-consume", body={**claim, "password": new_password}, read_timeout=30),
    ]
    recovery.bridge.side_effect = [Mock(status_code=204), Mock(status_code=401)]
    denied = recovery.client.post(reset_path, {"password": new_password})
    assert denied.status_code == 302
    assert "error_message=INVALID_PASSWORD_TOKEN" in denied.url


@pytest.mark.unit
def test_recent_request_skips_mail_and_authority_outage_fails_closed(recovery):
    recovery.bridge.return_value = Mock(status_code=429)
    url = recovery.prefix + "forgot-password/"
    assert recovery.client.post(url, {"email": recovery.user.email}).status_code == 200
    recovery.delivery.assert_not_called()
    recovery.bridge.return_value = Mock(status_code=503)
    assert recovery.client.post(url, {"email": recovery.user.email}).status_code == 503
    recovery.delivery.assert_not_called()

@pytest.mark.unit
def test_failed_celery_publish_does_not_acknowledge(recovery):
    recovery.delivery.side_effect = OSError("broker unavailable")
    recovery.bridge.return_value = Mock(status_code=200, json=lambda: {"token": "ef" * 32})
    response = recovery.client.post(recovery.prefix + "forgot-password/", {"email": recovery.user.email})
    assert response.status_code == 503
    assert [inv.args[0] for inv in recovery.bridge.call_args_list] == ["member-reset-issue"]


@pytest.mark.unit
def test_laravel_queue_and_reset_token_are_requested_atomically(recovery, settings):
    settings.PLANE_AUTH_MAIL_DRIVER = "laravel"
    recovery.bridge.return_value = Mock(status_code=202)
    response = recovery.client.post(recovery.prefix + "forgot-password/", {"email": recovery.user.email})
    assert response.status_code == 200
    assert recovery.bridge.call_count == 1
    assert recovery.bridge.call_args.kwargs["body"]["mail_site"].startswith("http://plane.test")
    recovery.delivery.assert_not_called()
