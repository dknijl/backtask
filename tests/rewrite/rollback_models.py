# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.
"""Run via the retained manage.py shell after HTTP reads and before the native server reopens."""

from hashlib import sha256
import json
import os
from uuid import UUID

from django.conf import settings
from plane.db.models import DeployBoard, FileAsset, Issue, IssueComment, Page, PageVersion, ProjectPage, WorkspaceMember

assert settings.DATABASES["default"]["NAME"].startswith("rewrite_fixture_")
rows = json.loads(os.environ["ROLLBACK_ROWS"])
issue = Issue.objects.get(pk=rows["issue"], created_by_id=rows["actor"])
assert issue.name == "切替後の課題" and issue.priority == "high" and issue.sequence_id == rows["sequence"]
assert Issue.objects.get(pk=UUID(int=30)).name == "Restored work item"
assert IssueComment.objects.get(pk=rows["comment"], issue=issue).comment_stripped == "切替後のコメント"
assert DeployBoard.objects.get(anchor=rows["anchor"]).entity_identifier == issue.project_id
page = Page.objects.get(pk=rows["page"], owned_by_id=rows["actor"])
assert page.name.endswith(" + received + offline") and "Updated " in page.description_html
assert sha256(bytes(page.description_binary)).hexdigest() == rows["page_sha256"]
assert PageVersion.objects.filter(page=page, owned_by_id=rows["actor"], description_html__contains="(saved)").exists()
assert ProjectPage.objects.filter(page=page, project=issue.project).exists()
asset = FileAsset.objects.get(pk=rows["asset"], issue=issue, is_uploaded=True)
with asset.asset.open("rb") as original_file:
    assert original_file.read() == "Post-cutover attachment\n切り戻し後の添付\n".encode()
assert asset.attributes["name"] == "移行.txt" and asset.asset_url == rows["asset_path"]
assert WorkspaceMember.objects.filter(
    workspace=issue.workspace, member__email="rollback-invited@example.test", role=15, is_active=True
).exists()
