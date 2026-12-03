# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

"""Populate a freshly migrated reference database for opt-in adoption tests (manage.py shell)."""
from uuid import UUID

from django.conf import settings
from django.db import transaction
from django.utils import timezone

from plane.db.models import (
    APIToken, DeployBoard, Issue, Page, Profile, Project, ProjectMember,
    ProjectPage, State, User, Workspace, WorkspaceMember, WorkspaceMemberInvite,
)
from plane.license.models import Instance, InstanceAdmin

if not settings.DATABASES["default"]["NAME"].startswith("rewrite_fixture_"):
    raise RuntimeError("Select a disposable database named rewrite_fixture_*")
with transaction.atomic():
    if Instance.objects.exists() or User.objects.exists() or Workspace.objects.exists():
        raise RuntimeError("This fixture requires an empty reference installation")
    instance = Instance.objects.create(instance_name="Fixture", instance_id="rewrite-fixture", current_version="1.5.1",
                                       is_setup_done=True, last_checked_at=timezone.now())
    owner = User.objects.create(id=UUID(int=1), email="owner@example.test", username="fixture-owner", is_active=True)
    owner.set_password("synthetic-fixture-password")
    owner.save()
    Profile.objects.get_or_create(user=owner)
    InstanceAdmin.objects.create(instance=instance, user=owner, role=20)
    guest = User.objects.create(id=UUID(int=2), email="guest@example.test", username="fixture-guest", is_active=True)
    guest.set_unusable_password()
    guest.save()
    workspace = Workspace.objects.create(id=UUID(int=10), name="Reference", slug="rewrite-fixture", owner=owner)
    WorkspaceMember.objects.create(workspace=workspace, member=owner, role=20)
    WorkspaceMember.objects.create(workspace=workspace, member=guest, role=5)
    project = Project.objects.create(id=UUID(int=20), name="Private", identifier="REF", workspace=workspace,
                                     network=0, guest_view_all_features=False)
    ProjectMember.objects.create(project=project, workspace=workspace, member=owner, role=20)
    ProjectMember.objects.create(project=project, workspace=workspace, member=guest, role=5)
    state = State.objects.create(id=UUID(int=21), project=project, workspace=workspace, name="Backlog",
                                 color="#777777", group="backlog", default=True)
    State.objects.create(id=UUID(int=22), project=project, workspace=workspace, name="Done",
                         color="#008800", group="completed")
    item = Issue.objects.create(id=UUID(int=30), project=project, workspace=workspace, created_by=owner,
                                state=state, name="Restored work item")
    # BaseModel obtains actor information from HTTP when available.
    Issue.objects.filter(pk=item.id).update(created_by=owner)
    published = Project.objects.create(id=UUID(int=40), name="Published", identifier="PUB", workspace=workspace)
    DeployBoard.objects.create(workspace=workspace, entity_name="project", entity_identifier=published.id,
                               anchor="rewrite-public-fixture")
    page = Page.objects.create(id=UUID(int=50), workspace=workspace, owned_by=owner, name="Existing page",
                               description_html="<p>Before adoption</p>")
    ProjectPage.objects.create(workspace=workspace, project=project, page=page)
    WorkspaceMemberInvite.objects.create(workspace=workspace, email="invitee@example.test", role=15,
                                         token="fixture-invitation", created_by=owner)
    for user, label in [(owner, "owner"), (guest, "guest")]:
        APIToken.objects.create(user=user, workspace=workspace, label=label, token=f"fixture-key-{label}")
