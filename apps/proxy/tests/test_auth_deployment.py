# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

"""Check source install/upgrade and release manifests in isolated directories."""

import base64
import json
import os
from pathlib import Path
import shlex
import shutil
import subprocess
import tempfile
import tarfile
import unittest


ROOT = Path(__file__).resolve().parents[3]
COMPOSE = shlex.split(os.environ.get("COMPOSE_BIN", "docker compose"))


def render(file, env_file, **options):
    output = subprocess.check_output(
        [*COMPOSE, "-f", str(file), "--env-file", str(env_file), "config", "--format", "json"],
        env=dict(os.environ, **options),
    )
    return json.loads(output)["services"]


def read_env(file):
    return dict(line.split("=", 1) for line in file.read_text().splitlines()
                if "=" in line and not line.startswith("#"))


class AuthDeployment(unittest.TestCase):
    def test_source_proxy_waits_for_selected_http_authority_only(self):
        # Substitute the readiness probe and clock. Execute the shipped entrypoint
        # to verify the proxy stays closed on failure and starts on recovery.
        with tempfile.TemporaryDirectory() as temp:
            work = Path(temp)
            probe = work / "wget"
            probe.write_text('#!/bin/sh\necho "$*" >> "$WORK/probes"\n[ -f "$WORK/ready" ] && echo ok\n')
            probe.chmod(0o755)
            sleep = work / "sleep"
            sleep.write_text('#!/bin/sh\n[ "$RECOVER" = yes ] || exit 1\ntouch "$WORK/ready"\n')
            sleep.chmod(0o755)
            drivers = ("PLANE_ADMIN_AUTH_DRIVER", "PLANE_USER_AUTH_DRIVER", "PLANE_AUTH_MAIL_DRIVER", "PLANE_NOTIFICATION_DRIVER")
            env = dict(os.environ, PATH=str(work) + ":" + os.environ["PATH"], WORK=str(work),
                       PLANE_LARAVEL_URL="http://private:8080/", **dict.fromkeys(drivers, "legacy"))
            command = ["sh", str(ROOT / "apps/proxy/start-source-proxy.sh"), "touch", str(work / "started")]
            subprocess.run(command, env=env, check=True)
            self.assertTrue((work / "started").exists())
            self.assertFalse((work / "probes").exists())
            for driver in drivers:
                (work / "started").unlink()
                (work / "ready").unlink(missing_ok=True)
                self.assertNotEqual(subprocess.run(command, env=dict(env, **{driver: "laravel"}, RECOVER="no")).returncode, 0)
                self.assertFalse((work / "started").exists())
                subprocess.run(command, env=dict(env, **{driver: "laravel"}, RECOVER="yes"), check=True)
                self.assertTrue((work / "started").exists())
            self.assertTrue(all(call.endswith("http://private:8080/internal/health")
                                for call in (work / "probes").read_text().splitlines()))

    def test_release_backup_pairs_database_and_private_keys(self):
        release = ROOT / "deployments/cli/community/install.sh"
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            install = root / "plane-app"
            install.mkdir()
            (install / "docker-compose.yaml").touch()
            (install / "plane.env").write_text("APP_KEY=fixture\nPLANE_AUTH_BRIDGE_TOKEN=fixture-token\n")
            (root / "PG_VERSION").write_text("16\n")
            script = """
                source "$1"
                COMPOSE_CMD=fixture_compose
                fixture_compose() { echo database-fixture; }
                docker() {
                    [[ "$*" == *pg_basebackup* ]] || return 1
                    tar -cf - PG_VERSION
                    return "$DATABASE_STATUS"
                }
                backup_container_dir() { return 0; }
                backupData
            """
            def run(status):
                return subprocess.run(["bash", "-c", script, "backup-test", str(release)], cwd=root,
                                      env=dict(os.environ, DATABASE_STATUS=str(status)), stdout=subprocess.DEVNULL)

            self.assertEqual(run(0).returncode, 0)
            backup = next((install / "backup").iterdir())
            self.assertEqual((backup / "plane.env").read_bytes(), (install / "plane.env").read_bytes())
            self.assertEqual((backup / "plane.env").stat().st_mode & 0o777, 0o600)
            self.assertEqual(backup.stat().st_mode & 0o777, 0o700)
            with tarfile.open(backup / "pgdata.tar.gz") as archive:
                self.assertEqual(archive.extractfile("pgdata/PG_VERSION").read(), b"16\n")
            self.assertNotEqual(run(1).returncode, 0)
            self.assertEqual(len(list((install / "backup").glob("*/pgdata.tar.gz"))), 1)

    def test_source_install_and_upgrade(self):
        for installation in ["new", "existing", "api-only"]:
            new = installation == "new"
            with self.subTest(installation=installation), tempfile.TemporaryDirectory() as temp:
                root = Path(temp)
                for filename in ["setup.sh", "docker-compose.yml", "docker-compose-local.yml"]:
                    shutil.copy(ROOT / filename, root / filename)
                for directory in [".", "apps/api", "apps/web", "apps/space", "apps/admin", "apps/live"]:
                    (root / directory).mkdir(parents=True, exist_ok=True)
                    shutil.copy(ROOT / directory / ".env.example", root / directory / ".env.example")
                if not new:
                    legacy = (root / ".env.example").read_text().split("# New source installs")[0]
                    if installation == "existing":
                        (root / ".env").write_text(legacy.replace('POSTGRES_PASSWORD="plane"', 'POSTGRES_PASSWORD=unchanged'))
                    (root / "apps/api/.env").write_text('SECRET_KEY="existing=key"\nWEB_URL=http://example.test\nEMAIL_LOG_RETENTION_DAYS=28\n')
                for tool in ["pnpm", "corepack"]:
                    executable = root / tool
                    executable.write_text("#!/bin/sh\nexit 0\n")
                    executable.chmod(0o755)
                setup_env = dict(os.environ, PATH=str(root) + ":" + os.environ["PATH"])
                subprocess.run(["bash", "setup.sh"], cwd=root, env=setup_env, stdout=subprocess.DEVNULL, check=True)
                installed = read_env(root / ".env")
                self.assertEqual(len(base64.b64decode(installed["APP_KEY"].removeprefix("base64:"), validate=True)), 32)
                self.assertEqual(len(installed["PLANE_AUTH_BRIDGE_TOKEN"]), 64)
                self.assertEqual(installed["SECRET_KEY"], read_env(root / "apps/api/.env")["SECRET_KEY"])
                if not new:
                    self.assertEqual(installed["SECRET_KEY"], '"existing=key"')
                if installation == "existing":
                    self.assertEqual(installed["POSTGRES_PASSWORD"], "unchanged")
                before = [(file, file.read_bytes()) for file in root.glob("**/.env")]
                subprocess.run(["bash", "setup.sh"], cwd=root, env=setup_env, stdout=subprocess.DEVNULL, check=True)
                for file, contents in before:
                    self.assertEqual(file.read_bytes(), contents)
                for manifest in ["docker-compose.yml", "docker-compose-local.yml"]:
                    services = render(root / manifest, root / ".env")
                    self.assertEqual("laravel" in services, new)
                    self.assertEqual(services["api"]["environment"]["PLANE_ADMIN_AUTH_DRIVER"], "laravel" if new else "django")
                    self.assertEqual("laravel-auth-worker" in services, new)
                    self.assertEqual("laravel-scheduler" in services, new)
                    self.assertEqual(services["api"]["environment"]["PLANE_USER_AUTH_DRIVER"], "laravel" if new else "django")
                    self.assertEqual(services["api"]["environment"]["PLANE_AUTH_MAIL_DRIVER"], "laravel" if new else "celery")
                    enabled = render(root / manifest, root / ".env", COMPOSE_PROFILES="laravel,laravel-mail")
                    for role in ("api", "worker", "beat-worker", "laravel-scheduler", "laravel-auth-worker"):
                        self.assertEqual(enabled[role]["environment"]["PLANE_NOTIFICATION_DRIVER"], "laravel" if new else "legacy")
                    self.assertIn("--queue=auth-mail,membership-mail,digest-mail", enabled["laravel-auth-worker"]["command"])
                    ingress = "proxy" if manifest == "docker-compose.yml" else "api-gateway"
                    dependency = enabled[ingress]["depends_on"]["laravel"]
                    self.assertEqual(dependency["condition"], "service_healthy")
                    self.assertFalse(dependency["required"])
                    self.assertEqual(enabled["laravel-scheduler"]["environment"]["EMAIL_LOG_RETENTION_DAYS"], "7" if new else "28")
                    self.assertFalse(enabled["laravel"].get("ports"))
                    self.assertIn("laravel-migrate", enabled["laravel"]["depends_on"])
                    self.assertEqual(enabled["laravel-auth-worker"]["environment"]["SECRET_KEY"], installed["SECRET_KEY"].strip('"'))

    def test_release_roles(self):
        release = ROOT / "deployments/cli/community"
        services = render(release / "docker-compose.yml", release / "variables.env")
        self.assertEqual(services["laravel"]["deploy"]["replicas"], 0)
        self.assertEqual(services["laravel-auth-worker"]["deploy"]["replicas"], 0)
        self.assertEqual(services["api"]["environment"]["PLANE_ADMIN_AUTH_DRIVER"], "django")
        self.assertNotIn("APP_KEY", services["proxy"]["environment"])
        self.assertNotIn("PLANE_AUTH_BRIDGE_TOKEN", services["proxy"]["environment"])
        self.assertNotIn("SECRET_KEY", services["laravel"]["environment"])
        self.assertFalse(services["laravel"].get("ports"))
        enabled = render(release / "docker-compose.yml", release / "variables.env", PLANE_NOTIFICATION_DRIVER="laravel")
        for role in ("api", "worker", "beat-worker", "laravel-scheduler", "laravel-auth-worker"):
            self.assertEqual(services[role]["environment"]["PLANE_NOTIFICATION_DRIVER"], "legacy")
            self.assertEqual(enabled[role]["environment"]["PLANE_NOTIFICATION_DRIVER"], "laravel")
        self.assertIn("--queue=auth-mail,membership-mail,digest-mail", enabled["laravel-auth-worker"]["command"])
        image_builds = render(release / "build.yml", release / "variables.env")
        for service in image_builds.values():
            build = service["build"]
            self.assertTrue((Path(build["context"]) / build.get("dockerfile", "Dockerfile")).is_file())

    def test_custom_build_image_names_and_digest_retention(self):
        release = ROOT / "deployments/cli/community"
        env = {"DOCKERHUB_USER": "myplane", "APP_RELEASE": "local", "EMAIL_LOG_RETENTION_DAYS": "28"}
        builds = render(release / "build.yml", release / "variables.env", **env)
        config = render(release / "docker-compose.yml", release / "variables.env", **env)
        targets = {name: name for name in builds}
        targets.update(worker="api", migrator="api")
        targets.update({"beat-worker": "api", "laravel-auth-worker": "laravel", "laravel-scheduler": "laravel"})
        for role, build in targets.items():
            self.assertEqual(config[role]["image"], builds[build]["image"], role)
        self.assertEqual(config["laravel-scheduler"]["environment"]["EMAIL_LOG_RETENTION_DAYS"], "28")
        self.assertEqual(config["worker"]["environment"]["EMAIL_LOG_RETENTION_DAYS"], "28")

    def test_release_installer_preserves_explicit_choices(self):
        release = ROOT / "deployments/cli/community"
        with tempfile.TemporaryDirectory() as temp:
            root = Path(temp)
            install = root / "plane-app"
            install.mkdir()
            current = install / "plane.env"
            backup = install / "plane.env.bak"

            def install_template():
                shutil.copy(release / "variables.env", current)
                subprocess.run(["bash", "-c", 'source "$1"; syncEnvFile && initializeLaravelAuth',
                                "auth-installer-test", str(release / "install.sh")],
                               cwd=root, env=dict(os.environ, CUSTOM_BUILD="false"), check=True, capture_output=True)
                return read_env(current)

            first = install_template()
            drivers = ["PLANE_ADMIN_AUTH_DRIVER", "PLANE_USER_AUTH_DRIVER", "PLANE_AUTH_MAIL_DRIVER", "PLANE_NOTIFICATION_DRIVER"]
            self.assertEqual([first[key] for key in drivers], ["laravel"] * 4)
            self.assertEqual(first["LARAVEL_AUTH_MAIL_WORKER_REPLICAS"], "1")
            self.assertEqual(len(base64.b64decode(first["APP_KEY"][7:], validate=True)), 32)
            shutil.copy(current, backup)
            second = install_template()
            for key in [*drivers, "APP_KEY", "PLANE_AUTH_BRIDGE_TOKEN"]:
                self.assertEqual(first[key], second[key])
            backup.write_text("POSTGRES_PASSWORD=legacy&password=\n")
            legacy = install_template()
            self.assertEqual([legacy[key] for key in drivers], ["django", "django", "celery", "legacy"])
            self.assertEqual(legacy["POSTGRES_PASSWORD"], "legacy&password=")


if __name__ == "__main__":
    unittest.main()
