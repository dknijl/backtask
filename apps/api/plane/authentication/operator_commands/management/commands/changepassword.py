# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

import getpass

from django.contrib.auth.management.commands.changepassword import Command as DjangoChangePassword
from django.core.management import CommandError, call_command


class Command(DjangoChangePassword):
    def handle(self, *args, **options):
        if options["database"] != "default":
            raise CommandError("Laravel owns credentials on the primary database")
        return call_command(
            "reset_password",
            options.get("username") or getpass.getuser(),
            stdout=self.stdout,
            stderr=self.stderr,
        )
