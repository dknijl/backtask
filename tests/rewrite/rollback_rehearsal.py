# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.
"""Rehearse upgrade, rollback to Django and reopening the native additions on one private PostgreSQL database.

Run with apps/api/.venv/bin/python tests/rewrite/rollback_rehearsal.py from a built checkout.
Requires PostgreSQL CLI, Redis, Mailpit, Docker with the Silo image from docker-compose-test.yml,
PHP/Composer and npm dependencies. PLANE_REFERENCE_API can select an archived apps/api source.
"""

import base64
from contextlib import ExitStack, contextmanager
import gzip
from hashlib import sha256
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import sys
import tarfile
import tempfile
from threading import Thread
from uuid import uuid4

import boto3
import requests

from rollback_journeys import BASE, INVITED, MEMBER, ORIGINAL, OWNER, PROJECT_API, Site, legacy_reads, native_writes

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "tests/Runtime"))
from serve_acceptance import PHP, collaboration_client, free_port, process, until  # noqa: E402

SILO = "docker.io/pgsty/silo@sha256:635197cb9f36d01bee221d34d1c7d7960f6a95c48b0b6c01d99cd13bdae51a46"


def archived_api(temp):
    if path := os.environ.get("PLANE_REFERENCE_API"):
        return Path(path).resolve()
    archive = ROOT / "docs/rewrite-inventory/reference"
    records = (archive / "manifest.txt").read_text().splitlines()
    tag, revision = records[0].split()
    assert tag == "HEAD" and re.fullmatch(r"[a-f0-9]{40}", revision)
    hashes = dict(reversed(line.split()) for line in records[1:])
    additions = archive / "source-additions.tar.gz"
    patch = gzip.decompress((archive / "tracked.patch.gz").read_bytes())
    assert sha256(additions.read_bytes()).hexdigest() == hashes["source-additions.tar.gz"]
    assert sha256(patch).hexdigest() == hashes["tracked.patch"]
    checkout = temp / "retained"
    checkout.mkdir()
    base = temp / "base.tar"
    subprocess.run(["git", "archive", "--output", str(base), revision, "apps/api"], cwd=ROOT, check=True)
    with tarfile.open(base) as source:
        source.extractall(checkout, filter="data")
    subprocess.run(["git", "apply", "--include=apps/api/**", "-"], input=patch, cwd=checkout, check=True)
    with tarfile.open(additions) as source:
        source.extractall(checkout, members=(m for m in source if m.name.startswith("apps/api/")), filter="data")
    return checkout / "apps/api"


@contextmanager
def hook_receiver():
    deliveries = []

    class Handler(BaseHTTPRequestHandler):
        def do_POST(self):
            payload = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
            deliveries.append((self.headers["X-Plane-Delivery"], payload))
            self.send_response(200)
            self.end_headers()

        def log_message(self, *_):
            pass

    with ThreadingHTTPServer(("127.0.0.1", 0), Handler) as receiver:
        thread = Thread(target=receiver.serve_forever, daemon=True)
        thread.start()
        try:
            yield f"http://127.0.0.1:{receiver.server_port}/events", deliveries
        finally:
            receiver.shutdown()
            thread.join()


def rehearsal(temp, stack, log):
    reference = archived_api(temp)
    pg_port, redis_port, smtp_port, inbox_port, app_port, silo_port = (free_port() for _ in range(6))
    name = "rewrite_fixture_" + uuid4().hex
    origin = f"http://127.0.0.1:{app_port}"
    object_origin = f"http://127.0.0.1:{silo_port}"
    inbox = f"http://127.0.0.1:{inbox_port}/api/v1/"
    env = {
        **os.environ,
        "APP_URL": origin,
        "WEB_URL": origin,
        "SPACE_URL": origin,
        "APP_ENV": "testing",
        "APP_CONFIG_CACHE": str(temp / "config.php"),
        "APP_KEY": "base64:" + base64.b64encode(os.urandom(32)).decode(),
        "PLANE_RUNTIME": "native",
        "PLANE_ADOPT_DATABASE": "true",
        "PLANE_STORAGE_PATH": str(temp / "local"),
        "LARAVEL_STORAGE_PATH": str(temp / "laravel"),
        "PLANE_DOCUMENT_CODEC": str(ROOT / "scripts/document-codec.mjs"),
        "DB_CONNECTION": "pgsql",
        "DB_URL": "",
        "DATABASE_URL": "",
        "DB_PASSWORD": "",
        "POSTGRES_PASSWORD": "",
        "REDIS_URL": f"redis://127.0.0.1:{redis_port}/0",
        "AMQP_URL": f"redis://127.0.0.1:{redis_port}/1",
        "SECRET_KEY": secrets.token_hex(40),
        "SKIP_ENV_VAR": "0",
        "EMAIL_HOST": "127.0.0.1",
        "EMAIL_PORT": str(smtp_port),
        "EMAIL_USE_TLS": "0",
        "EMAIL_USE_SSL": "0",
        "EMAIL_FROM": "qa@example.test",
        "EMAIL_HOST_USER": "",
        "EMAIL_HOST_PASSWORD": "",
        "WEBHOOK_ALLOWED_IPS": "127.0.0.1/32",
        "PLANE_ASSET_DISK": "s3",
        "AWS_ACCESS_KEY_ID": "rehearsal",
        "AWS_SECRET_ACCESS_KEY": secrets.token_hex(20),
        "AWS_S3_ENDPOINT_URL": object_origin,
        "AWS_S3_BUCKET_NAME": "rehearsal",
        "AWS_REGION": "us-east-1",
        "AWS_USE_PATH_STYLE_ENDPOINT": "true",
        "USE_MINIO": "0",
        "AWS_EC2_METADATA_DISABLED": "true",
        "PLANE_ADMIN_AUTH_DRIVER": "django",
        "PLANE_USER_AUTH_DRIVER": "django",
        "PLANE_NOTIFICATION_DRIVER": "legacy",
        "PLANE_AUTH_MAIL_DRIVER": "celery",
        "DJANGO_SETTINGS_MODULE": "plane.settings.local",
        "DEBUG": "0",
        "SESSION_SECURE_COOKIE": "0",
        "PLANE_API_BASE_URL": origin,
        "SESSION_COOKIE_SECURE": "0",
        "ALLOWED_HOSTS": "127.0.0.1,testserver",
    }
    for prefixes, value in [
        (("DB_HOST", "PGHOST", "POSTGRES_HOST"), str(temp)),
        (("DB_DATABASE", "PGDATABASE", "POSTGRES_DB"), name),
        (("DB_USERNAME", "PGUSER", "POSTGRES_USER"), "plane"),
        (("DB_PORT", "PGPORT", "POSTGRES_PORT"), str(pg_port)),
    ]:
        env.update(dict.fromkeys(prefixes, value))
    for subdir in (
        "laravel/logs",
        "laravel/framework/views",
        "laravel/framework/cache/data",
        "laravel/framework/sessions",
    ):
        (temp / subdir).mkdir(parents=True)

    def run(args, cwd=ROOT, **kwargs):
        return subprocess.run(args, cwd=cwd, env=env, check=True, stdout=log, stderr=log, **kwargs)

    def django(*command, stdin=None):
        run([sys.executable, str(reference / "manage.py"), *command], cwd=reference, input=stdin)

    def sql(statement):
        return subprocess.check_output(
            ["psql", "-XAt", "-v", "ON_ERROR_STOP=1", "-c", statement], env=env, text=True
        ).strip()

    run(["initdb", "-A", "trust", "--no-locale", "-E", "UTF8", "-U", "plane", "-D", str(temp / "pg")])
    pg = ["pg_ctl", "-D", str(temp / "pg")]
    run([*pg, "-l", str(temp / "postgres.log"), "-o", f"-k {temp} -p {pg_port} -h ''", "-w", "start"])
    stack.callback(run, [*pg, "-m", "fast", "-w", "stop"])
    run(["createdb", name])
    stack.enter_context(
        process(
            ["redis-server", "--bind", "127.0.0.1", "--port", str(redis_port), "--save", "", "--appendonly", "no"],
            cwd=temp,
            stdout=log,
            stderr=log,
        )
    )
    stack.enter_context(
        process(
            [
                "mailpit",
                "--listen",
                f"127.0.0.1:{inbox_port}",
                "--smtp",
                f"127.0.0.1:{smtp_port}",
                "--database",
                str(temp / "mail.db"),
            ],
            stdout=log,
            stderr=log,
        )
    )
    container = "plane-rollback-" + uuid4().hex
    run(
        [
            "docker",
            "run",
            "-d",
            "--rm",
            "--name",
            container,
            "--tmpfs",
            "/data",
            "-p",
            f"127.0.0.1:{silo_port}:9000",
            "-e",
            "MINIO_ROOT_USER=" + env["AWS_ACCESS_KEY_ID"],
            "-e",
            "MINIO_ROOT_PASSWORD=" + env["AWS_SECRET_ACCESS_KEY"],
            "--entrypoint",
            "silo",
            SILO,
            "server",
            "/data",
        ]
    )
    stack.callback(run, ["docker", "stop", "--time", "3", container])
    until(lambda: requests.get(object_origin + "/minio/health/ready", timeout=1).ok, timeout=30)
    s3 = boto3.client(
        "s3",
        endpoint_url=object_origin,
        region_name=env["AWS_REGION"],
        aws_access_key_id=env["AWS_ACCESS_KEY_ID"],
        aws_secret_access_key=env["AWS_SECRET_ACCESS_KEY"],
    )
    s3.create_bucket(Bucket=env["AWS_S3_BUCKET_NAME"])
    with (ROOT / "database/baseline/fresh.sql").open("rb") as schema:
        run(["psql", "-Xq", "-v", "ON_ERROR_STOP=1"], stdin=schema)
    django("migrate", "--check")
    django("shell", stdin=(ROOT / "tests/rewrite/reference_fixture.py").read_bytes())
    django("shell", stdin=(ROOT / "tests/rewrite/reference_reads.py").read_bytes())
    run([PHP, "artisan", "plane:database-preflight"])
    run([PHP, "artisan", "migrate", "--force", "--seed"])
    hook, deliveries = stack.enter_context(hook_receiver())
    native = [PHP, "artisan", "serve", "--host=127.0.0.1", f"--port={app_port}", "--no-reload"]

    def ready(path):
        until(lambda: requests.get(origin + path, timeout=1).ok, timeout=30)

    def edit_offline(options):
        opts = {**options, "saved": str(temp / "offline.bin")}
        collaboration_client(opts, env)
        collaboration_client({**opts, "resume": True}, env)

    def received_invites():
        return [
            m
            for m in requests.get(inbox + "messages", timeout=3).json()["messages"]
            if INVITED in [r["Address"] for r in m["To"]]
        ]

    def send_receipts():
        return ([m["ID"] for m in received_invites()], [delivery for delivery, _ in deliveries])

    def verify_handoff_guards():
        owner = Site(origin)
        owner.credentials(OWNER, ORIGINAL)
        timed_email = "timed@example.test"
        owner.json("POST", BASE + "invitations/", {"emails": [{"email": timed_email, "role": 15}]})
        result = owner.json("GET", BASE + "invitations/")
        timed = next(row for row in result if row["email"] == timed_email)
        hooks = PROJECT_API + "backtask-integrations/webhooks/"
        scoped = owner.json("POST", hooks, {"url": hook + "/project", "events": ["issue"]}, expected=201)
        for _ in range(2):
            failed = subprocess.run(
                [PHP, "artisan", "plane:django-handoff"], cwd=ROOT, env=env, capture_output=True, text=True
            )
            assert failed.returncode == 1
            assert "workspace_member_invites with a native deadline" in failed.stdout
            assert "Active project-only webhooks" in failed.stdout
        assert any(row["id"] == scoped["id"] and row["enabled"] for row in owner.json("GET", hooks))
        owner.response("DELETE", BASE + "invitations/" + timed["id"] + "/", 204)
        owner.json("PATCH", hooks + scoped["id"] + "/", {"enabled": False})
        run([PHP, "artisan", "plane:publish-membership-mail"])
        until(lambda: sql("SELECT count(*) FROM laravel_mail_jobs") == "0", timeout=20)

    with process(native, cwd=ROOT, env=env, stdout=log, stderr=log):
        ready("/health")
        fixture = json.loads((ROOT / "tests/Runtime/fixtures/v2-page.json").read_text())
        data = native_writes(origin, hook, fixture, edit_offline)
        run([PHP, "artisan", "plane:publish-membership-mail"])
        until(
            lambda: received_invites()
            and len(deliveries) == 1
            and sql("SELECT count(*) FROM laravel_mail_jobs") == "0",
            timeout=40,
        )
        saved_receipts = send_receipts()
        assert len(saved_receipts[0]) == 1 and len(set(saved_receipts[1])) == 1
        receipt_id, payload = deliveries[0]
        assert payload["event"] == "issue" and payload["data"]["id"] == data["issue"] and payload["action"] == "created"
        assert sql(f"SELECT state FROM laravel_domain_webhook_deliveries WHERE id='{receipt_id}'") == "sent"
        msg = requests.get(inbox + "message/" + saved_receipts[0][0], timeout=4).json()
        invite_url = next(link for link in re.findall(r'https?://[^\s<>"]+', msg["Text"]) if "invitation_id=" in link)
        verify_handoff_guards()
        print(
            "Laravel wrote credentials, issue, comment, attachment, Space board, offline page, invitation and Wiki.",
            flush=True,
        )

    run([PHP, "artisan", "plane:django-handoff"])
    # The candidate and its supervisors are down before the old writer starts on the very same origin and DB.
    legacy_env = {**env, "EMAIL_BACKEND": "django.core.mail.backends.smtp.EmailBackend"}
    worker_name = "rollback-worker@fixture"
    worker = [sys.executable, "-m", "celery", "-A", "plane"]
    with (
        process(
            [
                *worker,
                "worker",
                "--pool=solo",
                "--concurrency=1",
                "--hostname=" + worker_name,
                "--without-gossip",
                "--without-mingle",
                "--loglevel=warning",
            ],
            cwd=reference,
            env=legacy_env,
            stdout=log,
            stderr=log,
        ),
        process(
            [sys.executable, "manage.py", "runserver", f"127.0.0.1:{app_port}", "--noreload", "--nothreading"],
            cwd=reference,
            env=legacy_env,
            stdout=log,
            stderr=log,
        ),
    ):
        ready("/api/users/session/")
        data["invitation"] = legacy_reads(origin, data, invite_url, object_origin)
        # Use the application's ORM as a second oracle, including native and protected storage independently.
        env["ROLLBACK_ROWS"] = json.dumps({k: v for k, v in data.items() if "password" not in k and k != "api_key"})
        django("shell", stdin=(ROOT / "tests/rewrite/rollback_models.py").read_bytes())
        # Run the retained scheduled digest producer, then wait for an acknowledgement from the active old worker.
        django(
            "shell",
            "-c",
            "from plane.bgtasks.email_notification_task import stack_email_notification\n"
            "stack_email_notification.run()",
        )
        run([*worker, "inspect", "ping", "--destination", worker_name, "--timeout", "6"], cwd=reference)
        assert send_receipts() == saved_receipts
    with process(native, cwd=ROOT, env=env, stdout=log, stderr=log):
        ready("/health")
        member = Site(origin)
        member.credentials(MEMBER, data["password"])
        wiki = PROJECT_API + "wiki/" + data["wiki"] + "/"
        assert member.json("GET", wiki)["body"] == "追加テーブルの二版"
        assert [v["version"] for v in member.json("GET", wiki + "versions/")] == [2, 1]
        recipient = Site(origin)
        recipient.credentials(INVITED, data["invitee_password"])
        assert any(w["slug"] == "rewrite-fixture" for w in recipient.json("GET", "/api/users/me/workspaces/"))
        run([PHP, "artisan", "plane:publish-membership-mail"])
        assert sql("SELECT count(*) FROM laravel_mail_jobs") == "0"
        assert send_receipts() == saved_receipts
    print(
        "PASS: original Django authenticated and read the post-cutover records and exact private S3/page bytes. "
        "The independent Wiki and both versions survived. One SMTP invitation and one issue webhook receipt persisted."
    )


if __name__ == "__main__":
    with tempfile.TemporaryDirectory(dir="/tmp", prefix="plane-revert-") as directory:
        temp = Path(directory)
        with (temp / "test.log").open("w+b", buffering=0) as log, ExitStack() as stack:
            try:
                rehearsal(temp, stack, log)
            except BaseException:
                log.seek(0)
                # Keep private configuration and invitation links in the temporary directory.
                for line in log.read().decode(errors="replace").splitlines()[-14:]:
                    if not any(
                        key in line.lower()
                        for key in ("token", "password", "secret", "aws", "signature", "cookie", "x-amz")
                    ):
                        print(line[:350], file=sys.stderr)
                raise
