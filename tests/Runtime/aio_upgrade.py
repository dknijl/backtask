# Copyright (c) 2023-present Plane Software, Inc. and contributors.
# SPDX-License-Identifier: AGPL-3.0-only
"""Rehearse v1.5.1 AIO -> native -> v1.5.1 with disposable PostgreSQL and S3.

Preload the images in fixtures/aio-previous.yml, the previous image selected by
aio-upgrade.sh image, and an up-to-date native image. Set DOCKER_CONTEXT and
PLANE_NATIVE_IMAGE, then run using apps/api/.venv/bin/python from the checkout.
"""
from contextlib import ExitStack, closing
import json
import os
from pathlib import Path
import secrets
import shutil
import socket
import subprocess
from tempfile import TemporaryDirectory
import time
from urllib.parse import urlsplit
from uuid import UUID, uuid4

import boto3
import requests

ROOT = Path(__file__).resolve().parents[2]
UPGRADE = ROOT / "deployments/laravel/aio-upgrade.sh"
LAUNCH = ROOT / "deployments/aio/community/launch.sh"
SLUG = "previous-aio"
DB = "plane_aio_copy"
BYTES = "旧版から保持するファイル\n".encode()
AUTH = {"email": "aio-release@example.test", "password": "Old-AIO-Local-Verification-884!"}


def free_port():
    with closing(socket.socket()) as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


def ready(check, phase, timeout=180):
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        try:
            if check():
                return
        except (requests.ConnectionError, requests.Timeout):
            pass
        time.sleep(0.5)
    raise AssertionError(f"Timed out waiting for {phase}.")


def write_env(path, values):
    path.write_text("".join(f"{key}={value}\n" for key, value in values.items()))
    path.chmod(0o600)


class Legacy:
    def __init__(self, port):
        self.origin = f"http://127.0.0.1:{port}"
        self.http = requests.Session()
        self.http.trust_env = False

    def get(self, path):
        return self.http.get(self.origin + path, timeout=8, allow_redirects=False)

    def write(self, path, status=201, **options):
        token = self.get("/auth/get-csrf-token/").json()["csrf_token"]
        if form := options.get("data"):
            form["csrfmiddlewaretoken"] = token
        reply = self.http.post(self.origin + path, headers={"Origin": self.origin, "X-CSRFToken": token},
                               timeout=20, allow_redirects=False, **options)
        assert reply.status_code == status, (path, reply.status_code)
        return reply

    def login(self):
        reply = self.write("/auth/sign-in/", 302, data=AUTH.copy())
        assert "error" not in reply.headers["Location"].lower()
        assert self.get("/api/users/session/").json()["user"]["email"] == AUTH["email"]

    def populate(self):
        assert self.get("/api/instances/").json()["instance"]["is_setup_done"] is False
        self.write("/api/instances/admins/sign-up/", 302, data={**AUTH, "first_name": "AIO", "company_name": "Fixture"})
        self.login()
        workspace = self.write("/api/workspaces/", json={"name": "Earlier AIO", "slug": SLUG}).json()
        base = f"/api/workspaces/{SLUG}/projects/"
        project = self.write(base, json={"name": "旧AIO資料", "identifier": "LEG"}).json()
        issues = f"{base}{project['id']}/issues/"
        issue = self.write(issues, json={"name": "移行前に登録した課題"}).json()
        file = self.write(f"{issues}{issue['id']}/issue-attachments/",
                          files={"asset": ("retained.txt", BYTES, "text/plain")}).json()
        return {"slug": SLUG, "workspace": workspace["id"], "project": project["id"],
                "issue": issue["id"], "sequence": issue["sequence_id"], "asset": file["id"]}


def verify_rollback(port, fixture, native_issue, object_port=None, native_asset=None):
    legacy = Legacy(port)
    ready(lambda: legacy.get("/api/instances/").status_code == 200, "the released Supervisor API", 300)
    legacy.login()
    issues = f"/api/workspaces/{SLUG}/projects/{fixture['project']}/issues/"
    for issue, name in ((fixture["issue"], "移行前に登録した課題"), (native_issue, "切替後に保存した課題")):
        result = legacy.get(f"{issues}{issue}/")
        assert result.status_code == 200 and result.json()["name"] == name
    for issue, asset, expected in ((fixture["issue"], fixture["asset"], BYTES),
                                   (native_issue, native_asset, "切替後の添付\n".encode())):
        if not asset:
            continue
        files = legacy.get(f"{issues}{issue}/issue-attachments/").json()
        assert asset in {file["id"] for file in files}
        grant = legacy.get(f"/api/assets/v2/workspaces/{SLUG}/projects/{fixture['project']}/{asset}/")
        assert grant.status_code == 302
        signed = urlsplit(grant.headers["Location"])
        assert signed.hostname == "silo" and signed.path.startswith("/restored-uploads/")
        if object_port:
            # Preserve the signed Host while reaching the isolated S3 endpoint through its test bridge.
            file = requests.get(f"http://127.0.0.1:{object_port}{signed.path}?{signed.query}",
                                headers={"Host": signed.netloc}, timeout=10)
            assert file.status_code == 200 and file.content == expected


def rehearsal(temp, stack):
    assert os.environ.get("DOCKER_CONTEXT"), "Choose a disposable Docker engine"
    image = os.environ["PLANE_NATIVE_IMAGE"]
    reference = subprocess.check_output([UPGRADE, "image"], text=True).strip()
    for ref in (reference, image):
        subprocess.run(["docker", "image", "inspect", ref], stdout=subprocess.DEVNULL, check=True)
    project = "plane-aio-" + uuid4().hex[:10]
    db, app = f"{project}-database-1", f"{project}-reference-1"
    old_port, s3_port, new_port, rollback_port = [free_port() for _ in range(4)]
    source = temp / "plane.env"
    password, secret, mq = [secrets.token_hex(20) for _ in range(3)]
    settings = {
        "DOMAIN_NAME": "127.0.0.1", "APP_PROTOCOL": "http", "SITE_ADDRESS": ":80",
        "DATABASE_URL": f"postgresql://plane:{password}@database:5432/plane", "POSTGRES_PASSWORD": password,
        "AMQP_URL": f"amqp://plane:{mq}@mq:5672/", "AMQP_PASSWORD": mq, "REDIS_URL": "redis://cache:6379/",
        "AWS_REGION": "us-east-1", "AWS_S3_ENDPOINT_URL": "http://silo:9000", "AWS_ACCESS_KEY_ID": "fixture",
        "S3_PASSWORD": secret, "AWS_SECRET_ACCESS_KEY": secret, "AWS_S3_BUCKET_NAME": "uploads",
        "SECRET_KEY": secrets.token_hex(32), "LIVE_SERVER_SECRET_KEY": secrets.token_hex(32),
        "MINIO_ENDPOINT_SSL": "0", "ENABLE_INTROSPECTION": "0", "SKIP_ENV_VAR": "1", "WEB_CONCURRENCY": "1",
        "GUNICORN_WORKERS": "1", "CELERY_WORKER_CONCURRENCY": "1", "NODE_OPTIONS": "--max-old-space-size=192",
    }
    write_env(source, settings)
    shutil.copy(ROOT / "tests/Runtime/fixtures/aio-previous.yml", temp / "compose.yml")
    env = dict(os.environ, REFERENCE_PORT=str(old_port), OBJECT_PORT=str(s3_port), NATIVE_PORT=str(new_port),
               ROLLBACK_PORT=str(rollback_port), PREVIOUS_AIO_IMAGE=reference)
    cli = ["docker", "compose"] if subprocess.run(["docker", "compose", "version"], capture_output=True).returncode == 0 else ["docker-compose"]
    compose = [*cli, "-p", project, "--env-file", str(source), "-f", str(temp / "compose.yml")]
    stack.callback(subprocess.run, [*compose, "down", "-v"], env=env, check=False)
    subprocess.run([*compose, "up", "-d", "--pull", "never", "--wait", "edge", "database", "silo", "cache", "mq"], env=env, check=True)
    s3 = boto3.client("s3", endpoint_url=f"http://127.0.0.1:{s3_port}", region_name="us-east-1",
                      aws_access_key_id="fixture", aws_secret_access_key=secret)
    ready(lambda: requests.get(f"http://127.0.0.1:{s3_port}/minio/health/ready", timeout=3).ok, "S3 readiness")
    s3.create_bucket(Bucket="uploads")
    subprocess.run([*compose, "up", "-d", "--pull", "never", "reference"], env=env, check=True)
    legacy = Legacy(old_port)
    ready(lambda: legacy.get("/api/instances/").status_code == 200, "the released Supervisor API", 300)
    fixture = legacy.populate()
    tree = subprocess.check_output(["docker", "top", app, "-eo", "pid,args"], text=True)
    assert "supervisord" in tree and "gunicorn" in tree and "celery" in tree
    asset = UUID(fixture["asset"])
    pg = ["docker", "exec", db]
    def query(statement):
        return subprocess.check_output([*pg, "psql", "-U", "plane", "-d", "plane", "-Atc", statement], text=True).strip()
    ready(lambda: query(f"select count(*) from issue_activities where field='attachment' and new_identifier='{asset}'") == "1", "the original Celery attachment activity")
    key = query(f"select asset from file_assets where id='{asset}'")
    assert s3.get_object(Bucket="uploads", Key=key)["Body"].read() == BYTES
    subprocess.run(["docker", "stop", "--time", "30", app], check=True)
    snapshot = temp / "old.dump"
    with snapshot.open("wb") as archive:
        subprocess.run([*pg, "pg_dump", "-Fc", "--no-owner", "-U", "plane", "plane"], check=True, stdout=archive)
    subprocess.run([*pg, "createdb", "-U", "plane", DB], check=True)
    with snapshot.open("rb") as archive:
        subprocess.run(["docker", "exec", "-i", db, "pg_restore", "-U", "plane", "-d", DB, "--no-owner", "--exit-on-error"],
                       check=True, stdin=archive)
    clone = {**settings, "DATABASE_URL": settings["DATABASE_URL"].rsplit("/", 1)[0] + "/" + DB, "AWS_S3_BUCKET_NAME": "restored-uploads"}
    s3.create_bucket(Bucket=clone["AWS_S3_BUCKET_NAME"])
    for page in s3.get_paginator("list_objects_v2").paginate(Bucket="uploads"):
        for obj in page.get("Contents", []):
            s3.copy_object(Bucket=clone["AWS_S3_BUCKET_NAME"], Key=obj["Key"], CopySource={"Bucket": "uploads", "Key": obj["Key"]})
    env = dict(env, PLANE_AIO_NETWORK=project + "_default", PLANE_AIO_ENV_FILE=str(source),
               PLANE_AIO_COPY_URL=clone["DATABASE_URL"], PLANE_AIO_COPY_BUCKET=clone["AWS_S3_BUCKET_NAME"])
    subprocess.run([UPGRADE], check=True, env=env)
    sink = project + "-smtp"
    subprocess.run(["docker", "create", "--name", sink, "--network", env["PLANE_AIO_NETWORK"],
                    "--network-alias", "fixture-smtp", "--pull", "never", "--entrypoint", "python", reference,
                    "/tmp/aio_smtp.py"], check=True)
    stack.callback(subprocess.run, ["docker", "rm", "-f", sink], check=False)
    subprocess.run(["docker", "cp", str(ROOT / "tests/Runtime/fixtures/aio_smtp.py"), sink + ":/tmp/aio_smtp.py"], check=True)
    subprocess.run(["docker", "start", sink], check=True)
    env["PLANE_TEST_AIO_SMTP"] = sink
    target = temp / "copy.env"
    write_env(target, {**clone, "SKIP_ENV_VAR": "0", "EMAIL_HOST": "fixture-smtp", "EMAIL_PORT": "2525",
                       "EMAIL_FROM": "plane@example.test", "EMAIL_USE_TLS": "0", "EMAIL_USE_SSL": "0"})
    install = temp / "native"
    env.update(PLANE_INSTALL_DIR=str(install), PLANE_AIO_ENV_FILE=str(target), PLANE_ADOPT_DATABASE="true",
               PLANE_OFFLINE="1", PLANE_PORT=str(free_port()), APP_URL=f"http://127.0.0.1:{new_port}")
    subprocess.run([LAUNCH, "native", "prepare"], check=True, env=env)
    names = dict(line.split("=", 1) for line in (install / "native.env").read_text().splitlines())
    name = names["COMPOSE_PROJECT_NAME"]
    native = [*cli, "-p", name, "--env-file", str(install / "native.env"), "-f", str(install / "aio.yml")]
    stack.callback(subprocess.run, [*native, "down", "-v"], check=False)
    subprocess.run([LAUNCH, "native", "start"], check=True, env=env)
    receipt = temp / "receipt.json"
    receipt.write_text(json.dumps(fixture))
    result = subprocess.check_output(["node", str(ROOT / "tests/Runtime/aio_journey.mjs"), env["APP_URL"], str(receipt),
                                      f"{name}-plane-1", db, DB], text=True, env=env)
    print(result, flush=True)
    subprocess.run([LAUNCH, "native", "stop"], check=True, env=env)
    rollback = project + "-rollback"
    args = ["docker", "run", "-d", "--name", rollback, "--network", env["PLANE_AIO_NETWORK"],
            "--network-alias", "rollback", "--env-file", str(target), "--pull", "never", reference]
    stack.callback(subprocess.run, ["docker", "rm", "-f", rollback], check=False)
    subprocess.run(args, check=True)
    written = json.loads(result)
    verify_rollback(rollback_port, fixture, written["nativeIssue"], s3_port, written["nativeAsset"])
    print("Released Supervisor AIO read the original and post-cutover issues after rollback.")


if __name__ == "__main__":
    with TemporaryDirectory(prefix="plane-aio-v151-") as folder, ExitStack() as resources:
        rehearsal(Path(folder), resources)
