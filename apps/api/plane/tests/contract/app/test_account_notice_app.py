# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

from unittest.mock import Mock, patch

import pytest
from django.db import connection
from django.test import RequestFactory
from rest_framework.request import Request

from plane.app.views.user.base import UserEndpoint
from plane.authentication.adapter.credential import CredentialAdapter
from plane.authentication.auth_mail import AuthMailUnavailable
from plane.db.models import Profile, User

pytestmark = [pytest.mark.contract, pytest.mark.django_db]


@pytest.fixture
def notices(settings):
    settings.PLANE_AUTH_MAIL_DRIVER = "laravel"
    with connection.cursor() as cursor:
        cursor.execute("""CREATE TEMP TABLE laravel_account_notices
            (id uuid PRIMARY KEY, kind text, recipient text, site text)""")


@pytest.mark.parametrize("authority", ["laravel", "django"])
def test_activation_queues_once_for_the_transition_or_rolls_back(create_user, notices, settings, authority):
    settings.PLANE_USER_AUTH_DRIVER = authority
    User.objects.filter(pk=create_user.pk).update(is_active=False, last_logout_time=None)
    create_user.refresh_from_db()
    adapter = CredentialAdapter(request=RequestFactory().post("/auth/sign-in/"), provider="email")
    with patch("plane.authentication.adapter.base.record_account_notice", side_effect=AuthMailUnavailable):
        with pytest.raises(AuthMailUnavailable):
            adapter.save_user_data(create_user)
    create_user.refresh_from_db()
    assert not create_user.is_active
    stale = User.objects.get(pk=create_user.pk)
    with patch("plane.authentication.adapter.base.user_activation_email.delay") as celery:
        adapter.save_user_data(create_user)
        adapter.save_user_data(stale)
        celery.assert_not_called()
    with connection.cursor() as cursor:
        cursor.execute("SELECT kind, recipient FROM laravel_account_notices")
        assert cursor.fetchall() == [("activated", create_user.email)]
    create_user.refresh_from_db()
    assert create_user.is_active


@pytest.mark.parametrize("authority", ["laravel", "django"])
def test_deactivation_includes_durable_notice_or_rolls_back(create_user, notices, settings, authority):
    settings.PLANE_USER_AUTH_DRIVER = authority
    Profile.objects.get_or_create(user=create_user)
    request = Request(RequestFactory().delete("/api/users/me/"))
    request.user = create_user
    request._request.session = Mock()
    view = UserEndpoint()
    view.request = request
    with patch("plane.app.views.user.base.record_account_notice", side_effect=AuthMailUnavailable):
        with pytest.raises(AuthMailUnavailable):
            view.deactivate(request)
    create_user.refresh_from_db()
    assert create_user.is_active
    with patch("plane.app.views.user.base.user_deactivation_email.delay") as celery:
        assert view.deactivate(request).status_code == 204
        celery.assert_not_called()
    create_user.refresh_from_db()
    assert not create_user.is_active
    with connection.cursor() as cursor:
        cursor.execute("SELECT kind, recipient FROM laravel_account_notices")
        assert cursor.fetchall() == [("deactivated", create_user.email)]
