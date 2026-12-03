# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

import pytest

from plane.celery import app
from plane.license.api.serializers import InstanceSerializer
from plane.license.models import Instance


@pytest.mark.unit
def test_instance_metrics_are_not_scheduled():
    assert all(
        job["task"] != "plane.license.bgtasks.telemetry_metrics.push_instance_metrics"
        for job in app.conf.beat_schedule.values()
    )


@pytest.mark.unit
def test_legacy_admin_input_cannot_enable_telemetry():
    instance = Instance()
    serializer = InstanceSerializer(
        instance, data={"is_telemetry_enabled": True, "instance_name": "On-prem"}, partial=True
    )
    assert serializer.is_valid(), serializer.errors
    assert serializer.validated_data == {"instance_name": "On-prem"}
    assert instance.is_telemetry_enabled is False
