# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

import json
import os
from pathlib import Path
import shlex
import shutil
import subprocess
import tarfile
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[3]
AIO = ROOT / "deployments/aio/community"
SWARM = ROOT / "deployments/swarm/community/swarm.sh"
RELEASE = ROOT / "deployments/cli/community"


def config(file):
    return dict(
        line.split("=", 1)
        for line in file.read_text().splitlines()
        if "=" in line and not line.startswith("#")
    )


class Distribution(unittest.TestCase):
    def test_aio_distribution_can_be_prepared_twice_and_only_publishes_the_proxy(self):
        with tempfile.TemporaryDirectory() as path:
            work = Path(path)
            archive = work / "release.tar.gz"
            subprocess.run([AIO / "package.sh", "fixture", archive], check=True)
            with tarfile.open(archive) as bundle:
                bundle.extractall(work, filter="data")
            launcher = work / "plane-aio/launch.sh"
            subprocess.run(
                [launcher, "prepare"], cwd=work, check=True, capture_output=True
            )
            env = work / "plane.env"
            first = env.read_bytes()
            subprocess.run(
                [launcher, "prepare"], cwd=work, check=True, capture_output=True
            )
            self.assertEqual(env.read_bytes(), first)
            self.assertEqual(env.stat().st_mode & 0o777, 0o600)
            params = config(env)
            self.assertEqual(params["APP_RELEASE"], "fixture")
            self.assertEqual(params["PLANE_AUTH_MAIL_DRIVER"], "laravel")
            self.assertEqual(
                len(
                    {
                        params[k]
                        for k in (
                            "SECRET_KEY",
                            "LIVE_SERVER_SECRET_KEY",
                            "APP_KEY",
                            "PLANE_AUTH_BRIDGE_TOKEN",
                        )
                    }
                ),
                4,
            )
            cmd = shlex.split(os.getenv("COMPOSE_BIN", "docker compose"))
            result = subprocess.check_output(
                [
                    *cmd,
                    "--env-file",
                    str(env),
                    "-f",
                    str(work / "plane-aio/compose.yml"),
                    "--profile",
                    "*",
                    "config",
                    "--format",
                    "json",
                ],
                env=dict(
                    os.environ,
                    PLANE_AIO_ENV_FILE=str(env),
                    DATABASE_URL="postgresql://db/plane",
                    DOMAIN_NAME="plane.test",
                    EMAIL_LOG_RETENTION_DAYS="28",
                    APP_PROTOCOL="https",
                ),
            )
            services = json.loads(result)["services"]
            self.assertEqual(services["laravel-scheduler"]["environment"]["EMAIL_LOG_RETENTION_DAYS"], "28")
            self.assertEqual(
                [name for name, svc in services.items() if svc.get("ports")],
                ["plane-aio"],
            )
            for name in (
                "laravel",
                "laravel-migrator",
                "laravel-auth-worker",
                "laravel-scheduler",
            ):
                self.assertEqual(
                    services[name]["image"], "makeplane/plane-laravel:fixture"
                )
                self.assertEqual(
                    services[name]["environment"]["DB_URL"], "postgresql://db/plane"
                )
                self.assertEqual(
                    services[name]["environment"]["WEB_URL"], "https://plane.test"
                )
            self.assertFalse(services["plane-aio"]["environment"]["APP_KEY"])
            self.assertNotIn("SECRET_KEY", services["laravel"]["environment"])

    def test_aio_full_rollback_stops_the_old_scheduler_and_preserves_the_delivery_worker(self):
        with tempfile.TemporaryDirectory() as path:
            work = Path(path)
            (work / "plane.env").write_text("\n".join(f"{key}=fixture" for key in (
                "DOMAIN_NAME", "DATABASE_URL", "REDIS_URL", "AMQP_URL", "AWS_REGION", "AWS_ACCESS_KEY_ID",
                "AWS_SECRET_ACCESS_KEY", "AWS_S3_BUCKET_NAME", "SECRET_KEY", "LIVE_SERVER_SECRET_KEY",
            )))
            docker = work / "docker"
            docker.write_text("""#!/usr/bin/env bash
echo "$*" >> "$LOG"
if [[ "$*" == *"ps "* && "$*" == *"laravel-scheduler"* ]]; then echo "$OLD"; fi
""")
            docker.chmod(0o755)
            env = dict(os.environ, PATH=str(work) + ":" + os.environ["PATH"], LOG=str(work / "commands"))
            for old in ["", "existing-scheduler"]:
                (work / "commands").touch()
                (work / "commands").write_text("")
                subprocess.run([AIO / "launch.sh", "start"], cwd=work, env=dict(env, OLD=old), check=True)
                commands = (work / "commands").read_text().splitlines()
                active = next(i for i, cmd in enumerate(commands) if "up -d plane-aio" in cmd)
                stops = [i for i, cmd in enumerate(commands) if "stop laravel-scheduler" in cmd]
                self.assertEqual(len(stops), int(bool(old)))
                self.assertFalse(any("stop laravel-auth-worker" in cmd for cmd in commands))
                if old:
                    self.assertLess(stops[0], active)
                    for publish in ("plane:publish-membership-mail", "plane:publish-account-notices"):
                        self.assertTrue(any(publish in cmd for cmd in commands[active + 1:]))
                else:
                    self.assertFalse(any(" run " in cmd or "start laravel" in cmd for cmd in commands))

            with (work / "plane.env").open("a") as stream:
                stream.write("\nPLANE_AUTH_MAIL_DRIVER=laravel\n")
            (work / "commands").write_text("")
            subprocess.run([AIO / "launch.sh", "start"], cwd=work, env=dict(env, OLD="existing-scheduler"), check=True)
            mixed = (work / "commands").read_text().splitlines()
            stop = next(i for i, line in enumerate(mixed) if "stop laravel-scheduler" in line)
            switch = next(i for i, line in enumerate(mixed) if "up -d plane-aio" in line)
            start = next(i for i, line in enumerate(mixed) if "up -d laravel-scheduler" in line)
            self.assertLess(stop, switch)
            self.assertLess(switch, start)
            self.assertFalse(any("rm -f laravel-scheduler" in line for line in mixed))

    def test_existing_aio_only_generates_missing_laravel_keys_after_opt_in(self):
        with tempfile.TemporaryDirectory() as path:
            env = Path(path) / "plane.env"
            env.write_text("SECRET_KEY=retained\nPLANE_USER_AUTH_DRIVER=django\n")
            subprocess.run([AIO / "launch.sh", "prepare"], cwd=path, check=True)
            self.assertEqual(
                env.read_text(), "SECRET_KEY=retained\nPLANE_USER_AUTH_DRIVER=django\n"
            )
            env.write_text(
                env.read_text().replace("=django", "=laravel")
                + "APP_KEY=base64:already=saved==\n"
            )
            subprocess.run([AIO / "launch.sh", "prepare"], cwd=path, check=True)
            self.assertEqual(config(env)["APP_KEY"], "base64:already=saved==")
            self.assertEqual(len(config(env)["PLANE_AUTH_BRIDGE_TOKEN"]), 64)

    def test_aio_failure_stops_before_ingress_and_legacy_skips_the_migration(self):
        with tempfile.TemporaryDirectory() as path:
            work = Path(path)
            launcher = AIO / "launch.sh"
            subprocess.run(
                [launcher, "prepare"], cwd=work, check=True, capture_output=True
            )
            env = work / "plane.env"
            values = config(env)
            for key in (
                "DOMAIN_NAME",
                "DATABASE_URL",
                "REDIS_URL",
                "AMQP_URL",
                "AWS_REGION",
                "AWS_ACCESS_KEY_ID",
                "AWS_SECRET_ACCESS_KEY",
                "AWS_S3_BUCKET_NAME",
            ):
                values[key] = "fixture"

            def save():
                env.write_text(
                    "".join(f"{key}={value}\n" for key, value in values.items())
                )

            save()
            fake = work / "docker"
            fake.write_text(
                '#!/bin/sh\nprintf \'%s\\n\' "$*" >> "$CALLS"\ncase " $* " in *\' laravel-migrator \'*) exit 20;; esac\n'
            )
            fake.chmod(0o700)
            calls = work / "calls"
            command_env = {
                **os.environ,
                "PATH": str(work) + os.pathsep + os.environ["PATH"],
                "CALLS": str(calls),
            }
            run = subprocess.run(
                [launcher, "start"], cwd=work, env=command_env, capture_output=True
            )
            self.assertNotEqual(run.returncode, 0)
            self.assertIn("laravel-migrator", calls.read_text())
            self.assertNotIn("up -d plane-aio", calls.read_text())
            calls.write_text("")
            values.update(
                PLANE_ADMIN_AUTH_DRIVER="django",
                PLANE_USER_AUTH_DRIVER="django",
                PLANE_AUTH_MAIL_DRIVER="celery",
                PLANE_NOTIFICATION_DRIVER="legacy",
            )
            save()
            subprocess.run([launcher, "start"], cwd=work, env=command_env, check=True)
            self.assertIn("up -d plane-aio", calls.read_text())
            self.assertNotIn("laravel-migrator", calls.read_text())

    def test_native_swarm_template_secret_lifetime_and_subset(self):
        with tempfile.TemporaryDirectory() as path:
            work = Path(path)
            install = work / "plane-app"
            install.mkdir()
            shutil.copy(RELEASE / "variables.env", install / "plane.env")
            shutil.copy(RELEASE / "docker-compose.yml", install / "docker-compose.yml")
            script = 'source "$1"; initializeSwarmAuth "$2"; loadSwarmEnv; docker stack config -c "$DOCKER_FILE_PATH" > full; stageManifest full "laravel laravel-auth-worker" > partial; docker stack config -c partial'

            def run(fresh):
                return subprocess.check_output(
                    ["bash", "-ec", script, "swarm-check", str(SWARM), fresh],
                    cwd=work,
                    text=True,
                )

            subset = run("yes")
            self.assertIn("  laravel:", subset)
            self.assertNotIn("  proxy:", subset)
            self.assertNotIn("  api:", subset)
            self.assertIn("mode: host", (work / "full").read_text())
            settings = config(install / "plane.env")
            self.assertEqual(settings["PLANE_USER_AUTH_DRIVER"], "laravel")
            original = (
                (install / "plane.env")
                .read_text()
                .replace(
                    "PLANE_USER_AUTH_DRIVER=laravel", "PLANE_USER_AUTH_DRIVER=django"
                )
            )
            (install / "plane.env").write_text(original)
            run("no")
            self.assertEqual((install / "plane.env").read_text(), original)


if __name__ == "__main__":
    unittest.main()
