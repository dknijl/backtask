# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

from uuid import uuid4

from django.conf import settings
from django.db import DatabaseError, connection

from plane.authentication.laravel_bridge import SessionAuthorityUnavailable, private_post
from plane.bgtasks.forgot_password_task import forgot_password
from plane.bgtasks.magic_link_code_task import magic_link


class AuthMailUnavailable(SessionAuthorityUnavailable):
    status_code = 503
    default_detail = "Authentication mail is temporarily unavailable."


def enqueue_mail(body):
    try:
        response = private_post("mail", body=body)
    except SessionAuthorityUnavailable as exc:
        raise AuthMailUnavailable from exc
    if response.status_code != 202:
        raise AuthMailUnavailable


def send_magic_code(email, key, token):
    if settings.PLANE_AUTH_MAIL_DRIVER == "laravel":
        enqueue_mail({"kind": "magic", "to": email, "code": token})
    else:
        magic_link.delay(email, key, token)


def send_password_reset(first_name, email, uidb64, token, current_site):
    if settings.PLANE_AUTH_MAIL_DRIVER == "laravel":
        enqueue_mail({"kind": "reset", "to": email, "uidb64": uidb64, "token": token, "site": current_site})
    else:
        forgot_password.delay(first_name, email, uidb64, token, current_site)


def record_account_notice(kind, email, site=None):
    """Save a notice in the same PostgreSQL transaction as the account change."""
    try:
        with connection.cursor() as cursor:
            cursor.execute(
                "INSERT INTO laravel_account_notices (id, kind, recipient, site) VALUES (%s, %s, %s, %s)",
                [uuid4(), kind, email, site],
            )
    except DatabaseError as exc:
        raise AuthMailUnavailable from exc
