# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.
"""Exercise workspace exports over real HTTP in an isolated managed SQLite installation."""
import base64
import csv
import io
import json
import os
import signal
import sqlite3
import subprocess
import sys
import tempfile
import urllib.error
import urllib.request
import uuid
import zipfile
from http.cookiejar import CookieJar
from pathlib import Path
from xml.etree import ElementTree

from serve_acceptance import PHP, ROOT, KeepRedirect, children, free_port, until


def main():
    with tempfile.TemporaryDirectory(prefix="plane-exports-") as tmp:
        root = Path(tmp)
        local = root / "local"
        local.mkdir()
        log = (root / "serve.log").open("ab", buffering=0)
        port = free_port()
        origin = f"http://127.0.0.1:{port}"
        env = dict(os.environ, APP_URL=origin, APP_KEY="base64:" + base64.b64encode(os.urandom(32)).decode(), DB_CONNECTION="sqlite", DB_URL="",
                   DB_DATABASE=str(local / "database.sqlite"), PLANE_STORAGE_PATH=str(local),
                   LARAVEL_STORAGE_PATH=str(root / "storage"), PLANE_ASSET_DISK="local")
        for path in ("storage/logs", "storage/framework/views"):
            (root / path).mkdir(parents=True)
        browser = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(CookieJar()), KeepRedirect())
        anon = urllib.request.build_opener(KeepRedirect())

        def request(path, data=None, expected=200, client=browser):
            req = urllib.request.Request(origin + path, data=None if data is None else json.dumps(data).encode(),
                                         headers={"Content-Type": "application/json", "Accept": "application/json"})
            try:
                reply = client.open(req, timeout=8)
            except urllib.error.HTTPError as error:
                reply = error
            with reply:
                raw = reply.read()
                assert reply.status == expected, (path, reply.status, raw[:200])
                if reply.status == 302:
                    assert "error_" not in reply.headers["Location"]
                elif "application/json" in reply.headers.get("Content-Type", "") and raw:
                    return json.loads(raw)
                else:
                    return raw

        def db(sql, args=()):
            with sqlite3.connect(local / "database.sqlite", timeout=5) as conn:
                return conn.execute(sql, args).fetchall()

        def start():
            proc = subprocess.Popen([PHP, "artisan", "serve", "--host=127.0.0.1", f"--port={port}"], cwd=ROOT,
                                    env=env, stdout=log, stderr=log)
            try:
                until(lambda: request("/health").get("status") == "OK", timeout=15)
                return proc
            except BaseException:
                proc.terminate()
                proc.wait(15)
                raise

        proc = start()
        try:
            user = {"email": "exports@example.test", "password": str(uuid.uuid4()) + "Aa4!", "first_name": "Exporter"}
            admin_csrf = request("/api/instances/admins/csrf/")["csrf_token"]
            request("/api/instances/admins/sign-up/", {**user, "csrfmiddlewaretoken": admin_csrf}, 302)
            token = request("/auth/get-csrf-token/")["csrf_token"]
            request("/auth/sign-in/", {**user, "csrfmiddlewaretoken": token}, 302)
            body = {"csrfmiddlewaretoken": token}
            workspace = request("/api/workspaces/", {**body, "name": "Exports", "slug": "reports"}, 201)["id"]
            project = request("/api/workspaces/reports/projects/", {**body, "name": "Engineering", "identifier": "ENG"}, 201)["id"]
            title = '=表計算,"引用"\n改行'
            request(f"/api/workspaces/reports/projects/{project}/issues/", {**body, "name": title}, 201)
            until(lambda: db("select count(*) from laravel_mail_jobs where queue='domain'")[0][0] == 0)
            queue = until(lambda: next((pid for pid, cmd in children(proc.pid).items() if "queue:work" in cmd), None))
            os.kill(queue, signal.SIGSTOP)
            base = "/api/workspaces/reports/export-issues/"
            history = base + "?per_page=10&cursor=10:0:0"
            for provider in ["csv", "xlsx", "json"]:
                request(base, {**body, "provider": provider, "project": [project], "multiple": provider == "xlsx"})
            assert all(r["status"] == "queued" and not r["url"] for r in request(history)["results"])
            proc.terminate()
            assert proc.wait(timeout=15) == 0
            proc = None
            assert db("select count(*) from laravel_mail_jobs where queue='domain'")[0][0] == 3
            crashed = "--worker-crash" in sys.argv
            if crashed:
                # Die immediately after the real database queue reserves a delivery. The next worker
                # must respect its 90-second lease and reclaim it without an operator clearing jobs.
                reservation = r"""require 'vendor/autoload.php';
                $app = require 'bootstrap/app.php';
                $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
                $job = Illuminate\Support\Facades\Queue::connection('database')->pop('domain');
                if (!$job) { exit(1); }
                posix_kill(getmypid(), SIGKILL);"""
                dead = subprocess.run([PHP, "-r", reservation], cwd=ROOT, env=env, stdout=log, stderr=log)
                assert dead.returncode == -signal.SIGKILL
                assert db("select count(*) from laravel_mail_jobs where queue='domain' and reserved_at is not null")[0][0] == 1
            proc = start()
            def completed():
                rows = request(history)["results"]
                assert all(r["status"] != "failed" for r in rows)
                return rows if len(rows) == 3 and all(r["url"] and r["status"] == "completed" for r in rows) else None
            rows = until(completed, timeout=115 if crashed else 30)
            for r in rows:
                request(r["url"], expected=401, client=anon)
                with zipfile.ZipFile(io.BytesIO(request(r["url"]))) as archive:
                    fmt = r["provider"]
                    name = f"reports-{project if fmt == 'xlsx' else workspace}.{fmt}"
                    assert archive.namelist() == [name]
                    raw = archive.read(name)
                    if fmt == "json":
                        assert json.loads(raw)[0]["name"] == title
                    elif fmt == "csv":
                        assert next(csv.DictReader(io.StringIO(raw.decode())))["Name"] == "'" + title
                    else:
                        with zipfile.ZipFile(io.BytesIO(raw)) as workbook:
                            sheet = ElementTree.fromstring(workbook.read("xl/worksheets/sheet1.xml"))
                            assert title in [t.text for t in sheet.findall(".//{*}t")]
                            assert not sheet.findall(".//{*}f")
            db("update project_members set is_active=0 where project_id=?", [project])
            assert all(r["url"] is None for r in request(history)["results"])
            for r in rows:
                request(r["url"], expected=403)
            db("update workspace_members set is_active=0 where workspace_id=?", [workspace])
            request(history, expected=403)
            request(rows[0]["url"], expected=403)
            print("SQLite managed restart preserved queued CSV, JSON and XLSX reports. ZIP contents, Unicode, signed-in ownership and revoked access passed.")
        finally:
            if proc and proc.poll() is None:
                proc.terminate()
                proc.wait(15)
            log.close()


if __name__ == "__main__":
    main()
