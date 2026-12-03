# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

from django.conf import settings
from django_celery_beat.schedulers import DatabaseScheduler


class PlaneDatabaseScheduler(DatabaseScheduler):
    def enabled_models_qs(self):
        jobs = super().enabled_models_qs()
        # DatabaseScheduler keeps entries from prior releases, even after removing the config entry.
        if settings.PLANE_NOTIFICATION_DRIVER == "laravel":
            jobs = jobs.exclude(task="plane.bgtasks.email_notification_task.stack_email_notification")
        return jobs
