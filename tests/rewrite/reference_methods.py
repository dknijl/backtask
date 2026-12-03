# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.
"""Classify frozen Plane routes by their actual DRF action guard and bound URL arguments.

Run with apps/api/.venv/bin/python tests/rewrite/reference_methods.py. No database
or HTTP server is needed. This evidence addresses dispatch only, not response parity.
"""
import csv
import inspect
import os
from pathlib import Path
import re
import sys

root = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(root / "apps/api"))
os.environ.update(DJANGO_SETTINGS_MODULE="plane.settings.local", DEBUG="0", REDIS_URL="redis://127.0.0.1:1",
                  SECRET_KEY="synthetic-reference-audit")
import django
django.setup()

from django.urls import Resolver404, resolve
from plane.app.views.base import BaseViewSet
from rest_framework.test import APIRequestFactory

def path_for(pattern):
    path = (pattern.replace(r"(?P<pk>[^/.]+)", "<uuid:pk>").replace(r"(?P<format>[a-z0-9]+)", "json")
            .replace(r"\.", ".").replace("/?$", "/").replace("/$", "/"))
    def parameter(match):
        variable = match[1]
        if variable.startswith("uuid:") or variable == "estimate_point_id":
            return "00000000-0000-4000-8000-000000000001"
        if "format" in variable:
            return ".json"
        if variable == "str:issue_identifier":
            return "1"
        return "fixture"
    return re.sub(r"<([^>]+)>", parameter, path)

def classify(contract, method):
    try:
        path = path_for(contract)
        match = resolve(path)
    except Resolver404:
        return "unresolved", ""
    callback = match.func
    cls = getattr(callback, "cls", getattr(callback, "view_class", None))
    if not cls:
        return "function", callback.__name__
    action = getattr(callback, "actions", {}).get(method.lower(), method.lower())
    handler = getattr(cls, action, None)
    if not handler:
        return "missing-method", cls.__name__ + "." + action
    name = cls.__name__ + "." + action
    if issubclass(cls, BaseViewSet):
        view = cls(**callback.initkwargs)
        view.action = action
        view.request = APIRequestFactory().generic(method, path)
        view.kwargs = match.kwargs
        if not view._resolved_action_is_authorized():
            return "405-mixin-guard", name
    try:
        inspect.signature(handler).bind(object(), object(), *match.args, **match.kwargs)
    except TypeError:
        return "incompatible-url-arguments", name
    return "dispatchable", name

if __name__ == "__main__":
    writer = csv.writer(sys.stdout)
    writer.writerow(["package","pattern","method","reference_dispatch","reference_handler"])
    with (root / "docs/rewrite-inventory/backend.csv").open() as source:
        for row in csv.DictReader(source):
            if row["kind"].startswith("route:"):
                for method in row["methods_or_trigger"].split("|"):
                    if method not in ("HEAD", "OPTIONS"):
                        writer.writerow([row["work_package"], row["contract"], method, *classify(row["contract"], method)])
