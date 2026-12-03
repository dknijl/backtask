# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

from functools import partial
from uuid import uuid4

from django.conf import settings
from django.db import connection, transaction

from plane.bgtasks.project_add_user_email_task import project_add_user_email
from plane.bgtasks.project_invitation_task import project_invitation
from plane.bgtasks.workspace_invitation_task import workspace_invitation


def queue_membership_mail(kind, records, actor, site):
    """Persist delivery intent in the caller's membership transaction."""
    if settings.PLANE_NOTIFICATION_DRIVER == "laravel":
        # Invitations are create-once events. Rejoining a project can legitimately
        # generate another addition for the same membership row.
        events = [
            (uuid4() if kind == "project_addition" else row.id, kind, row.id, row.workspace_id, actor.id)
            for row in records
        ]
        with connection.cursor() as cursor:
            cursor.executemany(
                """INSERT INTO laravel_membership_deliveries (id, kind, object_id, workspace_id, actor_id)
                   VALUES (%s, %s, %s, %s, %s) ON CONFLICT (id) DO NOTHING""",
                events,
            )
        return

    for row in records:
        if kind == "workspace_invite":
            deliver = partial(workspace_invitation.delay, row.email, row.workspace_id, row.token, site, actor.email)
        elif kind == "project_invite":
            deliver = partial(project_invitation.delay, row.email, row.project_id, row.token, site, actor.email)
        else:
            deliver = partial(project_add_user_email.delay, site, row.id, actor.id)
        transaction.on_commit(deliver)
