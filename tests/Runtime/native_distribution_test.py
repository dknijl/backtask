# Copyright (c) 2023-present Plane Software, Inc. and contributors.
# SPDX-License-Identifier: AGPL-3.0-only
"""Check source and portable native installation entry points without a Docker daemon."""
import os
import stat
import subprocess
import tarfile
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
DIST = ROOT / "deployments" / "laravel"
CLI = ROOT / "deployments/cli/community/install.sh"
AIO = ROOT / "deployments/aio/community/launch.sh"


class NativeDistribution(unittest.TestCase):
    def test_image_copies_schema_sources_and_excludes_local_state(self):
        dockerfile = (ROOT / "Dockerfile.laravel").read_text().splitlines()
        context = (ROOT / "Dockerfile.laravel.dockerignore").read_text().splitlines()
        self.assertNotIn("COPY database database", dockerfile)
        self.assertNotIn("COPY bootstrap bootstrap", dockerfile)
        self.assertNotIn("!database/**", context)
        for directory in ("baseline", "migrations", "native-migrations", "seeders"):
            self.assertIn(f"COPY database/{directory} database/{directory}", dockerfile)
            self.assertIn(f"!database/{directory}/**", context)

    def test_native_installations_have_private_independent_state_and_do_not_replace_keys(self):
        with tempfile.TemporaryDirectory() as tmp:
            ids = set()
            keys = set()
            for command, layout in [(CLI, "postgres"), (AIO, "aio")]:
                install = Path(tmp) / layout
                env = dict(os.environ, PLANE_INSTALL_DIR=str(install), PLANE_NATIVE_IMAGE="qa:locked", PLANE_PORT="45721")
                subprocess.run([command, "native", "prepare"], env=env, check=True)
                settings = install / "native.env"
                first = settings.read_text()
                self.assertEqual(stat.S_IMODE(settings.stat().st_mode), 0o600)
                config = dict(line.split("=", 1) for line in first.splitlines())
                self.assertEqual(config["PLANE_LAYOUT"], layout)
                self.assertEqual(config["APP_URL"], "http://127.0.0.1:45721")
                self.assertEqual(config["PLANE_NATIVE_IMAGE"], "qa:locked")
                ids.add(config["COMPOSE_PROJECT_NAME"])
                keys.add(config["APP_KEY"])
                subprocess.run([install / "manage.sh", "prepare"], check=True, cwd=tmp, env=env)
                self.assertEqual(settings.read_text(), first)
                self.assertTrue((install / "plane-native-chart.tgz").is_file())
            self.assertEqual(len(ids), 2)
            self.assertEqual(len(keys), 2)

    def test_compose_cannot_open_a_database_owned_by_a_swarm_installation(self):
        with tempfile.TemporaryDirectory() as tmp:
            install = Path(tmp) / "isolated"
            env = dict(os.environ, PLANE_INSTALL_DIR=str(install), PLANE_ORCHESTRATOR="swarm")
            subprocess.run([DIST / "manage.sh", "prepare"], env=env, check=True)
            result = subprocess.run([DIST / "manage.sh", "start"], env=env, text=True, capture_output=True)
            self.assertNotEqual(result.returncode, 0)
            self.assertIn("managed by Swarm", result.stderr)

    def test_aio_import_keeps_one_key_and_the_literal_storage_credentials(self):
        with tempfile.TemporaryDirectory() as tmp:
            original = Path(tmp) / "old.env"
            original.write_text("SECRET_KEY='original$fixture'\nAWS_S3_BUCKET_NAME=restored-files\n")
            install = Path(tmp) / "native"
            key = "k" * 32
            env = dict(os.environ, PLANE_INSTALL_DIR=str(install), PLANE_AIO_ENV_FILE=str(original), APP_KEY=key)
            subprocess.run([AIO, "native", "prepare"], check=True, env=env)
            lines = (install / "native.env").read_text().splitlines()
            self.assertEqual([line for line in lines if line.startswith("APP_KEY=")], [f"APP_KEY='{key}'"])
            self.assertIn("SECRET_KEY='original$fixture'", lines)
            self.assertIn("PLANE_ASSET_DISK=s3", lines)
            with tarfile.open(install / "v151-migrations.tgz") as archive:
                self.assertEqual(set(archive.getnames()), {
                    "db/migrations/0126_project_issue_panel_japanese_default.py",
                    "license/migrations/0007_disable_instance_telemetry.py", "checkpoint.json",
                })

    def test_downloaded_cli_selects_the_bundled_immutable_release_tag_and_chart(self):
        with tempfile.TemporaryDirectory() as tmp:
            stage = Path(tmp)
            archive = stage / "launcher.tgz"
            subprocess.run([DIST / "package.sh", "v2.1.3", archive], check=True)
            subprocess.run(["tar", "-xzf", archive, "-C", stage], check=True)
            cli = stage / "setup.sh"
            cli.write_bytes(CLI.read_bytes())
            cli.chmod(0o755)
            target = stage / "installation"
            subprocess.run([cli, "native", "prepare"], env=dict(os.environ, PLANE_INSTALL_DIR=str(target)), check=True)
            config = dict(line.split("=", 1) for line in (target / "native.env").read_text().splitlines())
            self.assertEqual(config["PLANE_NATIVE_IMAGE"], "makeplane/plane-native:v2.1.3")
            with tarfile.open(target / "plane-native-chart.tgz") as chart:
                self.assertIn("native/Chart.yaml", chart.getnames())
                self.assertTrue(all(name == "native" or name.startswith("native/") for name in chart.getnames()))
            self.assertNotIn("APP_KEY", (stage / "plane-native" / "bundle.env").read_text())


if __name__ == "__main__":
    unittest.main()
