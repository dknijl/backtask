# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

"""Drain and restore an explicitly selected, fresh two-engine QA Swarm.

The fixture must contain exactly one fresh Plane stack and one worker. Both
engines must already have the native image. The installation and engines are
disposable. The drain is reverted even if a staged assertion fails.
"""

import argparse
import json
import os
from pathlib import Path
import re
import subprocess
import tempfile
import time


ROOT = Path(__file__).resolve().parents[2]
ROLES = {"db", "web", "ingress", "worker", "scheduler", "collaboration"}


def docker(context, *args):
    return subprocess.check_output(["docker", "--context", context, *args], text=True).strip()


def until(check, failure, seconds=150):
    end = time.monotonic() + seconds
    while time.monotonic() < end:
        if check():
            return
        time.sleep(1)
    raise AssertionError(failure)


def rows(context, *args):
    return [json.loads(line) for line in docker(context, *args, "--format", "{{json .}}").splitlines()]


def check_state_node(manager, worker, installation):
    settings = dict(line.split("=", 1) for line in (installation / "native.env").read_text().splitlines() if "=" in line)
    stack = settings["COMPOSE_PROJECT_NAME"]
    assert re.fullmatch(r"plane-native-[0-9a-f]{12}", stack)
    assert settings["PLANE_ORCHESTRATOR"] == "swarm" and settings["PLANE_LAYOUT"] == "postgres"
    origin = settings["APP_URL"]
    assert re.fullmatch(r"http://127\.0\.0\.1:[0-9]+", origin)
    state = (installation / "state-node").read_text().strip()
    other = docker(worker, "info", "--format", "{{.Swarm.NodeID}}")
    assert state and other and state != other
    assert docker(manager, "info", "--format", "{{.Swarm.NodeID}}") == state
    nodes = rows(manager, "node", "ls")
    assert {n["ID"] for n in nodes} == {state, other}
    assert all(n["Status"] == "Ready" and n["Availability"] == "Active" for n in nodes)
    image = settings["PLANE_NATIVE_IMAGE"]
    assert docker(manager, "image", "inspect", image, "--format", "{{.Id}}") == docker(worker, "image", "inspect", image, "--format", "{{.Id}}")
    services = {stack + "_" + role for role in ROLES}
    assert {r["Name"] for r in rows(manager, "service", "ls")} == services | {stack + "_migration"}
    for name in services | {stack + "_migration"}:
        constraints = json.loads(docker(manager, "service", "inspect", name, "--format", "{{json .Spec.TaskTemplate.Placement.Constraints}}"))
        assert [c.replace(" ", "") for c in constraints] == ["node.id==" + state], name
    assert not docker(worker, "ps", "-aq") and not docker(worker, "volume", "ls", "-q")
    manager_volumes = {stack + "_database", stack + "_assets"}
    assert manager_volumes <= set(docker(manager, "volume", "ls", "-q").splitlines())

    def converged():
        return all(s["Replicas"] == "1/1" for s in rows(manager, "stack", "services", stack))

    def unscheduled():
        for service in services:
            tasks = rows(manager, "service", "ps", "--no-trunc", "--filter", "desired-state=running", service)
            if len(tasks) != 1 or tasks[0]["Node"] or not tasks[0]["CurrentState"].startswith("Pending"):
                return False
            if "no suitable node" not in tasks[0]["Error"] or "constraint" not in tasks[0]["Error"]:
                return False
        return not docker(manager, "ps", "-q", "--filter", "label=com.docker.stack.namespace=" + stack)

    with tempfile.TemporaryDirectory(prefix="plane-swarm-receipt-") as cache:
        receipt = str(Path(cache) / "member.json")

        def journey(mode):
            subprocess.run(["node", "tests/Runtime/packaged_journey.mjs", mode, origin, receipt], cwd=ROOT,
                           env={**os.environ, "DOCKER_CONTEXT": manager}, check=True)

        until(converged, "The fresh stack did not reach one healthy replica for every role.")
        journey("fresh")
        probe = stack + "-worker-probe"
        docker(manager, "service", "create", "--detach=true", "--no-resolve-image", "--name", probe,
               "--constraint", "node.id==" + other, "--entrypoint", "php", image, "-r", "sleep(600);")
        try:
            until(lambda: bool(docker(worker, "ps", "-q", "--filter", "label=com.docker.swarm.service.name=" + probe)),
                  "The worker could not start a task from the same native image.")
            try:
                docker(manager, "node", "update", "--availability", "drain", state)
                until(unscheduled, "Expected all Plane services to remain pending with a placement constraint.")
                assert not docker(worker, "volume", "ls", "-q"), "An empty replacement volume was created on the worker."
                busy = rows(worker, "ps")
                assert len(busy) == 1 and busy[0]["Names"].startswith(probe + "."), "Unexpected Plane tasks on the worker."
                print("Drained the storage manager. Six Plane services pending, control task running on the worker, zero worker volumes.", flush=True)
            finally:
                docker(manager, "node", "update", "--availability", "active", state)
            until(converged, "Plane services did not recover on the original storage node.")
            journey("restored")
            assert manager_volumes <= set(docker(manager, "volume", "ls", "-q").splitlines())
            assert not docker(worker, "volume", "ls", "-q")
        finally:
            docker(manager, "service", "rm", probe)
        print("Original member session, issue, document and protected file survived the drain.", flush=True)


if __name__ == "__main__":
    if not __debug__:
        raise SystemExit("Run with Python assertions enabled to retain the dedicated-cluster checks.")
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--manager", required=True, help="Docker context of the disposable manager")
    parser.add_argument("--worker", required=True, help="Docker context of its distinct disposable worker")
    parser.add_argument("--installation", type=Path, required=True)
    args = parser.parse_args()
    check_state_node(args.manager, args.worker, args.installation)
