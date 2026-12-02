# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

import pytest
from django.conf import settings

from plane.db.models import Profile, Project


@pytest.mark.unit
def test_default_language():
    assert settings.LANGUAGE_CODE == "ja"
    assert Profile().language == "ja"
    assert Profile(language="fr").language == "fr"


@pytest.mark.unit
def test_project_issue_list_is_opt_in():
    assert Project().issue_list_panel_enabled is False
