# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

"""Read the synthetic fixture through the actual Django URL resolver."""
import json
from uuid import UUID

from django.conf import settings
from django.test import override_settings
from rest_framework.test import APIClient
from plane.db.models import Issue

assert settings.DATABASES["default"]["NAME"].startswith("rewrite_fixture_")
base = f"/api/v1/workspaces/rewrite-fixture/projects/{UUID(int=20)}/work-items/"
with override_settings(ALLOWED_HOSTS=["testserver"], CACHES={"default": {"BACKEND": "django.core.cache.backends.locmem.LocMemCache"}}):
    client = APIClient()
    for label in ("owner", "guest"):
        client.credentials(HTTP_X_API_KEY=f"fixture-key-{label}")
        for path in (base, f"{base}{UUID(int=30)}/"):
            response = client.get(path)
            print(json.dumps({"caller": label, "path": path, "status": response.status_code,
                              "body": response.json(), "issues": Issue.objects.count()}))
