# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

"""``stack_email_notification`` must hand each per-issue email only that issue's log ids.

Previously every email for a receiver got all of the receiver's log ids, so the
concurrent send tasks updated the same ``email_notification_logs`` rows and
deadlocked (and the first email marked every issue's logs as sent).
"""

from unittest import mock
from uuid import uuid4

import pytest

from plane.bgtasks.email_notification_task import stack_email_notification
from plane.db.models import EmailNotificationLog


@pytest.mark.unit
@pytest.mark.django_db
def test_each_email_gets_only_its_issue_log_ids(create_user):
    issue_a, issue_b = uuid4(), uuid4()
    logs = {
        issue: [
            EmailNotificationLog.objects.create(
                receiver=create_user,
                triggered_by=create_user,
                entity_identifier=issue,
                entity_name="issue",
                entity="issue",
                data={},
            ).id
            for _ in range(2)
        ]
        for issue in (issue_a, issue_b)
    }

    with mock.patch("plane.bgtasks.email_notification_task.send_email_notification.delay") as delay:
        stack_email_notification()

    sent = {call.kwargs["issue_id"]: sorted(call.kwargs["email_notification_ids"]) for call in delay.call_args_list}
    assert sent == {issue: sorted(ids) for issue, ids in logs.items()}
    assert not EmailNotificationLog.objects.filter(processed_at__isnull=True).exists()


@pytest.mark.unit
@pytest.mark.django_db
def test_old_beat_message_leaves_pending_logs_for_laravel(create_user, settings):
    settings.PLANE_NOTIFICATION_DRIVER = "laravel"
    entry = EmailNotificationLog.objects.create(
        receiver=create_user, triggered_by=create_user, entity_identifier=uuid4(), entity_name="issue", entity="issue"
    )
    with mock.patch("plane.bgtasks.email_notification_task.send_email_notification.delay") as delay:
        stack_email_notification()
    entry.refresh_from_db()
    assert entry.processed_at is None
    delay.assert_not_called()


@pytest.mark.unit
@pytest.mark.django_db
def test_old_custom_database_schedule_is_filtered_only_in_laravel_mode(settings):
    from django_celery_beat.models import IntervalSchedule, PeriodicTask
    from plane.celery import app
    from plane.utils.beat_scheduler import PlaneDatabaseScheduler

    interval, _ = IntervalSchedule.objects.get_or_create(every=5, period=IntervalSchedule.MINUTES)
    digest = PeriodicTask.objects.create(
        name="previously installed digest",
        task="plane.bgtasks.email_notification_task.stack_email_notification",
        interval=interval,
    )
    other = PeriodicTask.objects.create(name="unrelated task", task="other.task", interval=interval)
    scheduler = PlaneDatabaseScheduler(app=app, lazy=True)
    settings.PLANE_NOTIFICATION_DRIVER = "laravel"
    assert not scheduler.enabled_models_qs().filter(pk=digest.pk).exists()
    assert scheduler.enabled_models_qs().filter(pk=other.pk).exists()
    settings.PLANE_NOTIFICATION_DRIVER = "legacy"
    assert scheduler.enabled_models_qs().filter(pk=digest.pk).exists()


@pytest.mark.unit
@pytest.mark.django_db
@pytest.mark.parametrize("last_field", ["description", "name"])
def test_description_mention_records_the_mentioned_recipient_without_any_other_subscriber(
    workspace, create_user, last_field
):
    import json

    from plane.bgtasks.notification_task import notifications
    from plane.db.models import Issue, IssueActivity, Project, ProjectMember, State, User, UserNotificationPreference

    project = Project.objects.create(workspace=workspace, name="Mention digest", identifier="MENT")
    state = State.objects.create(workspace=workspace, project=project, group="backlog", name="Backlog")
    issue = Issue.objects.create(
        workspace=workspace, project=project, state=state, name="Mention", created_by=create_user
    )
    recipient = User.objects.create(email="mention@example.test", username="mentioned")
    ProjectMember.objects.create(workspace=workspace, project=project, member=recipient, role=15)
    UserNotificationPreference.objects.get_or_create(user=recipient)
    mention = f'<mention-component entity_name="user_mention" entity_identifier="{recipient.pk}"></mention-component>'
    event = IssueActivity.objects.create(
        workspace=workspace, project=project, issue=issue, actor=create_user, field=last_field, new_value=mention
    )
    activities = [
        {
            "id": str(event.pk),
            "actor_id": str(create_user.pk),
            "field": last_field,
            "issue_detail": {"id": str(issue.pk)},
            "verb": "updated",
            "new_value": mention,
            "created_at": event.created_at.isoformat(),
            "comment": "Mentioned",
        }
    ]
    notifications(
        "issue.activity.updated",
        str(issue.pk),
        str(project.pk),
        str(create_user.pk),
        False,
        json.dumps(activities),
        json.dumps({"description_html": mention}),
        "{}",
    )
    logs = EmailNotificationLog.objects.filter(entity_identifier=issue.pk)
    assert list(logs.values_list("receiver_id", flat=True)) == [recipient.pk]
    assert logs.get().data["issue_activity"]["field"] == "mention"
