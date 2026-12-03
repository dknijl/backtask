# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.
"""Export the retained ORM's on_delete rules for db/legacy soft-deletable models."""
import json
import os
from pathlib import Path
import sys

root = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(root / "apps/api"))
os.environ.update(DJANGO_SETTINGS_MODULE="plane.settings.local", DEBUG="0",
                  REDIS_URL="redis://127.0.0.1:1", SECRET_KEY="synthetic-reference-audit")
import django

django.setup()
from django.apps import apps

models = list(apps.get_models(include_auto_created=True))
rules = {model._meta.db_table: [] for model in models
         if any(field.column == "deleted_at" for field in model._meta.local_fields)}
for model in models:
    for field in model._meta.local_fields:
        parent = field.related_model
        if parent is None or parent._meta.db_table not in rules:
            continue
        rules[parent._meta.db_table].append([model._meta.db_table, field.column,
                                              field.remote_field.on_delete.__name__])
lines = [json.dumps(table) + ": " + json.dumps(sorted(rules[table]), separators=(",", ":")) for table in sorted(rules)]
print("{\n  " + ",\n  ".join(lines) + "\n}")
