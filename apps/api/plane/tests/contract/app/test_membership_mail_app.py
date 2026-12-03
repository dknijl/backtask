# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

from unittest.mock import patch

import pytest
from django.db import connection
from django.urls import reverse

from plane.db.models import Project, ProjectMember, ProjectMemberInvite, User, WorkspaceMember, WorkspaceMemberInvite

pytestmark = [pytest.mark.contract, pytest.mark.django_db]


@pytest.fixture
def project(workspace, create_user):
    project = Project.objects.create(workspace=workspace, name="Invite mail", identifier="IMAIL")
    ProjectMember.objects.create(workspace=workspace, project=project, member=create_user, role=20)
    return project


def test_project_invite_legacy_producer(
    session_client, workspace, project, settings, django_capture_on_commit_callbacks
):
    settings.PLANE_NOTIFICATION_DRIVER = "legacy"
    with patch("plane.bgtasks.project_invitation_task.project_invitation.delay") as send:
        with django_capture_on_commit_callbacks(execute=True):
            response = session_client.post(
                reverse("project-member-invite", kwargs={"slug": workspace.slug, "project_id": project.id}),
                {"emails": [{"email": "new@example.test", "role": 15}]},
                format="json",
            )
    assert response.status_code == 200
    invite = ProjectMemberInvite.objects.get(email="new@example.test", project=project)
    assert send.call_args.args[:3] == (invite.email, project.id, invite.token)


@pytest.fixture
def deliveries(settings):
    settings.PLANE_NOTIFICATION_DRIVER = "laravel"
    # PHP owns this table; the Django test database only applies Django migrations.
    with connection.cursor() as cursor:
        cursor.execute("""CREATE TEMP TABLE laravel_membership_deliveries (
            id uuid PRIMARY KEY, kind text, object_id uuid, workspace_id uuid, actor_id uuid,
            state text DEFAULT 'pending')""")


def test_pending_workspace_invite_commits_an_id_only_delivery(session_client, workspace, deliveries):
    url = reverse("workspace-invitations", kwargs={"slug": workspace.slug})
    body = {"emails": [{"email": "new@example.test", "role": 15}]}
    assert session_client.post(url, body, format="json").status_code == 200
    assert session_client.post(url, body, format="json").status_code == 200
    invitation = WorkspaceMemberInvite.objects.get(email="new@example.test", workspace=workspace)
    with connection.cursor() as cursor:
        cursor.execute("SELECT kind, object_id, workspace_id, actor_id FROM laravel_membership_deliveries")
        assert cursor.fetchall() == [("workspace_invite", invitation.id, workspace.id, invitation.created_by_id)]


def test_project_invite_retries_keep_one_receipt(session_client, workspace, project, deliveries):
    url = reverse("project-member-invite", kwargs={"slug": workspace.slug, "project_id": project.id})
    body = {"emails": [{"email": "j" * 50 + "@" + "example" * 8 + ".test", "role": 15}]}
    assert session_client.post(url, body, format="json").status_code == 200
    assert session_client.post(url, body, format="json").status_code == 200
    invitation = ProjectMemberInvite.objects.get(project=project)
    with connection.cursor() as cursor:
        cursor.execute("SELECT kind, object_id FROM laravel_membership_deliveries")
        assert cursor.fetchall() == [("project_invite", invitation.id)]


def test_project_additions_queue_only_on_membership_changes(session_client, project, workspace, deliveries):
    user = User.objects.create(email="existing@example.test", username="existing")
    WorkspaceMember.objects.create(workspace=workspace, member=user, role=15)
    url = f"/api/workspaces/{workspace.slug}/projects/{project.id}/members/"
    body = {"members": [{"member_id": str(user.id), "role": 15}]}
    assert session_client.post(url, body, format="json").status_code == 201
    assert session_client.post(url, body, format="json").status_code == 201
    member = ProjectMember.objects.get(member=user, project=project)
    member.is_active = False
    member.save(update_fields=["is_active"])
    assert session_client.post(url, body, format="json").status_code == 201
    with connection.cursor() as cursor:
        cursor.execute("SELECT kind, object_id FROM laravel_membership_deliveries")
        assert cursor.fetchall() == [("project_addition", member.id)] * 2


def test_historical_invitation_messages_are_private(api_client, workspace, project):
    for model, route, extras in (
        (WorkspaceMemberInvite, "workspace-join", {}),
        (ProjectMemberInvite, "project-join", {"project_id": project.id}),
    ):
        invite = model.objects.create(
            workspace=workspace,
            email="history@example.test",
            token="historical-proof",
            message="archived message containing historical-proof",
            **extras,
        )
        response = api_client.get(reverse(route, kwargs={"slug": workspace.slug, "pk": invite.id, **extras}))
        assert response.status_code == 200
        assert "message" not in response.data
        assert "historical-proof" not in response.content.decode()
