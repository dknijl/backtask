# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

from django.contrib.auth.hashers import PBKDF2PasswordHasher
from django.contrib.auth.management.commands.createsuperuser import Command as DjangoCreateSuperuser
from django.core.management import CommandError
from django.test.utils import override_settings

from plane.authentication.credentials import new_password_verifier
from plane.authentication.laravel_bridge import SessionAuthorityUnavailable
from plane.authentication.utils.password import is_password_strong


class BootstrapHasher(PBKDF2PasswordHasher):
    """The stock command's UserManager inserts a user with make_password's preferred hasher."""

    def encode(self, password, salt, iterations=None):
        if not is_password_strong(password):
            raise CommandError("Password is too common please set a complex password")
        try:
            return new_password_verifier(password)
        except SessionAuthorityUnavailable as exc:
            raise CommandError("Laravel credential service is unavailable") from exc


class Command(DjangoCreateSuperuser):
    def handle(self, *args, **options):
        if options["database"] != "default":
            raise CommandError("Laravel owns credentials on the primary database")
        with override_settings(PASSWORD_HASHERS=[f"{__name__}.BootstrapHasher"]):
            return super().handle(*args, **options)
