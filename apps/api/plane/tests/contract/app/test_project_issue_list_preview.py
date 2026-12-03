# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

import pytest

from plane.db.models import Project, ProjectMember, State


@pytest.fixture
def project(workspace, create_user):
    project = Project.objects.create(workspace=workspace, name="試用", identifier="WEB")
    ProjectMember.objects.create(workspace=workspace, project=project, member=create_user, role=20)
    return project


@pytest.mark.contract
@pytest.mark.django_db
def test_search_and_update(session_client, workspace, project, create_user, mock_celery):
    states = [
        State.objects.create(workspace=workspace, project=project, name=name, group=group)
        for name, group in [("未着手", "unstarted"), ("完了", "completed")]
    ]
    url = f"/api/workspaces/{workspace.slug}/projects/{project.id}/issues/"
    for name, state in [("議事録の校正", states[0]), ("議事録の承認", states[1]), ("資料の送付", states[0])]:
        response = session_client.post(url, {"name": name, "state_id": str(state.id)}, format="json")
        assert response.status_code == 201, response.data
        if name == "議事録の校正":
            issue = response.data
    detail_url = f"{url}{issue['id']}/"
    result = session_client.patch(
        detail_url,
        {"assignee_ids": [str(create_user.id)], "target_date": "2027-01-18", "state_id": str(states[1].id)},
        format="json",
    )
    assert result.status_code == 204, result.data
    saved = session_client.get(detail_url).json()
    assert saved["target_date"] == "2027-01-18"
    assert saved["state_id"] == str(states[1].id)
    assert saved["assignee_ids"] == [str(create_user.id)]

    for query in ("議事録", f"web-{issue['sequence_id']}", f"#{issue['sequence_id']}"):
        result = session_client.get(
            url, {"issue_search": query, "state": str(states[1].id), "assignees": str(create_user.id), "per_page": 1}
        ).json()
        assert [row["id"] for row in result["results"]] == [str(issue["id"])]
        assert not result["next_page_results"]

    assert session_client.get(url, {"issue_search": "該当なし"}).json()["results"] == []
    assert session_client.get(url, {"issue_search": "議事録", "per_page": 1}).json()["next_page_results"]


@pytest.mark.contract
@pytest.mark.django_db
def test_preview_flag_is_shared_project_setting(session_client, workspace, project, mock_celery):
    url = f"/api/workspaces/{workspace.slug}/projects/{project.id}/"
    assert session_client.get(url).json()["issue_list_panel_enabled"] is False
    for enabled in (True, False):
        assert session_client.patch(url, {"issue_list_panel_enabled": enabled}, format="json").status_code == 200
        assert session_client.get(url).json()["issue_list_panel_enabled"] is enabled
