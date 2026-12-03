# Copyright (c) 2023-present Plane Software, Inc. and contributors.
# SPDX-License-Identifier: AGPL-3.0-only
"""Run inside the released v1.5.1 Django AIO, on a stopped site's restored copy."""
import json
import os
import re
from pathlib import PurePosixPath
from urllib.parse import urlsplit

import boto3
from django.core.management import call_command
from django.db import connection
from django.db.migrations.recorder import MigrationRecorder
from django.db.models import Exists, OuterRef
from plane.db.models import FileAsset, IssueActivity


def location(url):
    parts = urlsplit(url)
    return parts.hostname, parts.port or 5432, parts.path.lstrip("/")


if location(os.environ["PLANE_AIO_SOURCE_URL"]) == location(os.environ["DATABASE_URL"]):
    raise RuntimeError("Select the restored PostgreSQL database, distinct from the original AIO database.")
with open("/tmp/plane-checkpoint.json") as source:
    target = set(json.load(source)["django_migrations"])
steps = {"db.0126_project_issue_panel_japanese_default", "license.0007_disable_instance_telemetry"}
history = {f"{app}.{name}" for app, name in MigrationRecorder(connection).applied_migrations()}
if history - target or (target - steps) - history:
    raise RuntimeError("This offline step requires the released v1.5.1 Django migration graph.")
if "laravel_admin_migrations" in connection.introspection.table_names():
    raise RuntimeError("Select the original Django-only backup before native or pilot adoption.")
call_command("migrate", interactive=False, verbosity=1)

# Legacy multipart saves wrote the S3 object and an attachment activity, even though the
# FileAsset's size and completion flag remained at their model defaults.
confirmed = IssueActivity.objects.filter(
    workspace_id=OuterRef("workspace_id"), project_id=OuterRef("project_id"), issue_id=OuterRef("issue_id"),
    actor_id=OuterRef("created_by_id"), verb="created", field="attachment", new_identifier=OuterRef("id"),
)
files = FileAsset.objects.filter(
    entity_type="ISSUE_ATTACHMENT", is_uploaded=False, is_deleted=False, issue_id__isnull=False,
).filter(Exists(confirmed)).order_by("id")
recovered = 0
objects = boto3.client(
    "s3", endpoint_url=os.environ.get("AWS_S3_ENDPOINT_URL") or None,
    region_name=os.environ.get("AWS_REGION", "us-east-1"),
)
for file in files.iterator(chunk_size=200):
    key = file.asset.name
    info = objects.head_object(Bucket=os.environ["AWS_S3_BUCKET_NAME"], Key=key)
    size = int(info["ContentLength"])
    attributes = dict(file.attributes or {})
    attributes.setdefault("name", re.sub(r"^[0-9a-f]{32}-", "", PurePosixPath(key).name))
    attributes["type"] = info.get("ContentType") or "application/octet-stream"
    attributes["size"] = size
    FileAsset.objects.filter(pk=file.pk, is_uploaded=False).update(attributes=attributes, size=size, is_uploaded=True)
    recovered += 1
print(f"Restored {recovered} legacy attachments with matching committed activity and stored bytes.")
