# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

# Python imports
from secrets import token_urlsafe

# Django imports
from django.core.exceptions import ValidationError
from django.core.validators import validate_email
from django.db import transaction
from django.shortcuts import get_object_or_404
from django.utils import timezone

# Third Party imports
from rest_framework.response import Response
from rest_framework import status
from rest_framework.permissions import AllowAny

# Module imports
from .base import BaseViewSet, BaseAPIView
from plane.app.serializers import (
    ProjectMemberInviteSerializer,
    ProjectMemberInvitePublicSerializer,
)
from plane.app.permissions import allow_permission, ROLE
from plane.db.models import (
    ProjectMember,
    ProjectMemberInvite,
    WorkspaceMember,
    Project,
    ProjectUserProperty,
)
from plane.db.models.project import ProjectNetwork
from plane.bgtasks.membership_mail import queue_membership_mail
from plane.utils.host import base_host


class ProjectInvitationsViewset(BaseViewSet):
    serializer_class = ProjectMemberInviteSerializer
    model = ProjectMemberInvite

    search_fields = []

    def get_queryset(self):
        return self.filter_queryset(
            super()
            .get_queryset()
            .filter(workspace__slug=self.kwargs.get("slug"))
            .filter(project_id=self.kwargs.get("project_id"))
            .select_related("project")
            .select_related("workspace", "workspace__owner")
        )

    # Every invitation action (list/retrieve/destroy, like create) is limited to
    # project admins.
    @allow_permission([ROLE.ADMIN])
    def list(self, request, slug, project_id):
        return super().list(request)

    @allow_permission([ROLE.ADMIN])
    def retrieve(self, request, slug, project_id, pk):
        return super().retrieve(request)

    @allow_permission([ROLE.ADMIN])
    def destroy(self, request, slug, project_id, pk):
        return super().destroy(request)

    @allow_permission([ROLE.ADMIN])
    @transaction.atomic
    def create(self, request, slug, project_id):
        emails = request.data.get("emails", [])

        if not isinstance(emails, list) or not emails:
            return Response({"error": "Emails are required"}, status=status.HTTP_400_BAD_REQUEST)

        roles = {}
        for item in emails:
            if not isinstance(item, dict) or not isinstance(item.get("email"), str):
                return Response({"error": "A valid email is required"}, status=status.HTTP_400_BAD_REQUEST)
            address = item["email"].strip().lower()
            try:
                validate_email(address)
            except ValidationError:
                return Response({"error": "A valid email is required"}, status=status.HTTP_400_BAD_REQUEST)
            role = item.get("role", ROLE.GUEST.value)
            if role not in (ROLE.GUEST.value, ROLE.MEMBER.value, ROLE.ADMIN.value):
                return Response({"error": "Invalid project role"}, status=status.HTTP_400_BAD_REQUEST)
            roles[address] = role

        project = get_object_or_404(Project.objects.select_for_update(), pk=project_id, workspace__slug=slug)
        workspace_roles = WorkspaceMember.objects.filter(
            workspace_id=project.workspace_id, member__email__in=roles, is_active=True
        ).values_list("member__email", "role")
        for address, role in workspace_roles:
            if role in (ROLE.GUEST.value, ROLE.ADMIN.value) and roles[address.lower()] != role:
                return Response(
                    {"error": "You cannot invite a user with different role than workspace role"},
                    status=status.HTTP_400_BAD_REQUEST,
                )

        pending = set(
            ProjectMemberInvite.objects.filter(project=project, responded_at__isnull=True, email__in=roles).values_list(
                "email", flat=True
            )
        )
        project_invitations = ProjectMemberInvite.objects.bulk_create(
            [
                ProjectMemberInvite(
                    email=address,
                    workspace_id=project.workspace_id,
                    project=project,
                    token=token_urlsafe(32),
                    role=role,
                    created_by=request.user,
                )
                for address, role in roles.items()
                if address not in pending
            ],
            batch_size=10,
        )
        queue_membership_mail(
            "project_invite", project_invitations, request.user, base_host(request=request, is_app=True)
        )

        return Response({"message": "Email sent successfully"}, status=status.HTTP_200_OK)


class UserProjectInvitationsViewset(BaseViewSet):
    serializer_class = ProjectMemberInviteSerializer
    model = ProjectMemberInvite

    def get_queryset(self):
        return self.filter_queryset(
            super()
            .get_queryset()
            .filter(email=self.request.user.email)
            .select_related("workspace", "workspace__owner", "project")
        )

    @allow_permission([ROLE.ADMIN, ROLE.MEMBER], level="WORKSPACE")
    def create(self, request, slug):
        project_ids = request.data.get("project_ids", [])

        # Get the workspace user role
        workspace_member = WorkspaceMember.objects.get(member=request.user, workspace__slug=slug, is_active=True)

        # Get all the projects
        projects = Project.objects.filter(id__in=project_ids, workspace__slug=slug).only("id", "network")
        # Check if user has permission to join each project
        for project in projects:
            if project.network == ProjectNetwork.SECRET.value and workspace_member.role != ROLE.ADMIN.value:
                return Response(
                    {"error": "Only workspace admins can join private project"},
                    status=status.HTTP_403_FORBIDDEN,
                )

        workspace_role = workspace_member.role
        workspace = workspace_member.workspace

        # Membership writes use only the project IDs validated above: projects in
        # this workspace that passed the network check.
        validated_project_ids = [str(p.id) for p in projects]

        # If the user was already part of the project, reactivate them with the
        # same role a new joiner gets; a previous project role is not restored.
        _ = ProjectMember.objects.filter(
            workspace__slug=slug, project_id__in=validated_project_ids, member=request.user, is_active=False
        ).update(is_active=True, role=workspace_role, updated_by=request.user, updated_at=timezone.now())

        ProjectMember.objects.bulk_create(
            [
                ProjectMember(
                    project_id=project_id,
                    member=request.user,
                    role=workspace_role,
                    workspace=workspace,
                    created_by=request.user,
                )
                for project_id in validated_project_ids
            ],
            ignore_conflicts=True,
        )

        ProjectUserProperty.objects.bulk_create(
            [
                ProjectUserProperty(
                    project_id=project_id,
                    user=request.user,
                    workspace=workspace,
                    created_by=request.user,
                )
                for project_id in validated_project_ids
            ],
            ignore_conflicts=True,
        )

        return Response({"message": "Projects joined successfully"}, status=status.HTTP_201_CREATED)


class ProjectJoinEndpoint(BaseAPIView):
    permission_classes = [AllowAny]

    @transaction.atomic
    def post(self, request, slug, project_id, pk):
        project_invite = get_object_or_404(
            ProjectMemberInvite.objects.select_for_update(), pk=pk, project_id=project_id, workspace__slug=slug
        )

        token = request.data.get("token", "")

        # Validate the token to verify the user received the invitation email
        if not token or project_invite.token != token:
            return Response(
                {"error": "You do not have permission to join the project"},
                status=status.HTTP_403_FORBIDDEN,
            )

        # Require an authenticated session — the accepting user must be the
        # person who was invited.
        if not request.user.is_authenticated:
            return Response(
                {"error": "Authentication required to accept project invitation"},
                status=status.HTTP_401_UNAUTHORIZED,
            )
        if request.user.email.lower() != project_invite.email.lower():
            return Response(
                {"error": "You do not have permission to accept this invitation"},
                status=status.HTTP_403_FORBIDDEN,
            )

        if project_invite.responded_at is None:
            accepted = request.data.get("accepted", False)
            if not isinstance(accepted, bool):
                return Response(
                    {"error": "`accepted` must be a boolean"},
                    status=status.HTTP_400_BAD_REQUEST,
                )
            project_invite.accepted = accepted
            project_invite.responded_at = timezone.now()
            project_invite.save()

            if project_invite.accepted:
                # Use the authenticated user directly — they've already been
                # validated as the invite recipient above.
                user = request.user

                # Check if user is a part of workspace
                workspace_member = WorkspaceMember.objects.filter(workspace__slug=slug, member=user).first()
                # Add him to workspace
                if workspace_member is None:
                    _ = WorkspaceMember.objects.create(
                        workspace_id=project_invite.workspace_id,
                        member=user,
                        role=(15 if project_invite.role >= 15 else project_invite.role),
                    )
                else:
                    # Else make him active
                    workspace_member.is_active = True
                    workspace_member.save()

                # Check if the user was already a member of the invited project
                # then activate the user.  The lookup must be scoped to
                # `project_id` — a workspace-wide lookup reactivates whatever
                # membership the user already had (typically a project they were
                # removed from) and leaves the invited project without a member
                # row (SECUR-234).
                project_member = ProjectMember.objects.filter(
                    workspace_id=project_invite.workspace_id,
                    project_id=project_id,
                    member=user,
                ).first()
                if project_member is None:
                    # Create a Project Member
                    _ = ProjectMember.objects.create(
                        project_id=project_id,
                        member=user,
                        role=project_invite.role,
                    )
                else:
                    # The invitation's role is what the inviting admin chose; the
                    # stale role on a deactivated row must not survive the rejoin.
                    project_member.is_active = True
                    project_member.role = project_invite.role
                    project_member.save()

                return Response(
                    {"message": "Project Invitation Accepted"},
                    status=status.HTTP_200_OK,
                )

            return Response(
                {"message": "Project Invitation was not accepted"},
                status=status.HTTP_200_OK,
            )

        return Response(
            {"error": "You have already responded to the invitation request"},
            status=status.HTTP_400_BAD_REQUEST,
        )

    def get(self, request, slug, project_id, pk):
        project_invitation = get_object_or_404(ProjectMemberInvite, workspace__slug=slug, project_id=project_id, pk=pk)
        serializer = ProjectMemberInvitePublicSerializer(project_invitation)
        return Response(serializer.data, status=status.HTTP_200_OK)
