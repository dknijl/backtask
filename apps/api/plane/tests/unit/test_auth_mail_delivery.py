# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

from unittest.mock import Mock, patch

import pytest
from django.test import override_settings

from plane.authentication.auth_mail import AuthMailUnavailable, send_magic_code, send_password_reset


@override_settings(PLANE_AUTH_MAIL_DRIVER="laravel")
def test_magic_mail_waits_for_durable_acceptance():
    with patch("plane.authentication.auth_mail.private_post", return_value=Mock(status_code=202)) as submit:
        send_magic_code("member@example.test", "magic_member@example.test", "12345678")
    submit.assert_called_once_with("mail", body={"kind": "magic", "to": "member@example.test", "code": "12345678"})


@override_settings(PLANE_AUTH_MAIL_DRIVER="laravel")
def test_rejected_reset_mail_does_not_fall_back_to_a_second_worker():
    with (
        patch("plane.authentication.auth_mail.private_post", return_value=Mock(status_code=500)),
        patch("plane.bgtasks.forgot_password_task.forgot_password.delay") as legacy,
        pytest.raises(AuthMailUnavailable),
    ):
        send_password_reset("Member", "member@example.test", "uid", "token", "https://plane.example/spaces/")
    legacy.assert_not_called()


@override_settings(PLANE_AUTH_MAIL_DRIVER="celery")
def test_existing_installation_uses_its_original_mail_task():
    with patch("plane.bgtasks.forgot_password_task.forgot_password.delay") as legacy:
        send_password_reset("Member", "member@example.test", "uid", "token", "https://plane.example/spaces/")
    legacy.assert_called_once_with("Member", "member@example.test", "uid", "token", "https://plane.example/spaces/")
