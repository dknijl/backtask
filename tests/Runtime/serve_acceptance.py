# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

"""Exercise the root launcher with Mailpit, a disposable database, and localhost-only receivers.

Use --sqlite --collaboration --webhooks for the automatic local install, npm codec, and
failure/replay checks. Omit --sqlite for a separate PostgreSQL cluster and native codec.
Requires PHP 8.4+, Mailpit, ps, locked Composer/npm dependencies and, for PG mode, PG tools.
"""

import base64
import contextlib
import json
import hashlib
import hmac
from http import HTTPStatus
from http.cookiejar import CookieJar
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from threading import Event, Thread
import os
from pathlib import Path
import re
import signal
import shutil
import stat
import sys
import socket
import sqlite3
import subprocess
import tempfile
import time
import urllib.request
import uuid

ROOT = Path(__file__).resolve().parents[2]
PHP = os.getenv("PHP_BINARY", "php")


def free_port():
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


def until(check, timeout=10):
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        try:
            value = check()
            if value:
                return value
        except (ConnectionError, OSError):
            pass
        time.sleep(0.1)
    raise AssertionError(f"Timed out waiting for {check.__name__}")


def children(pid):
    rows = subprocess.check_output(["ps", "-eo", "pid=,ppid=,command="], text=True)
    result = {}
    for row in rows.strip().splitlines():
        child, parent, command = row.split(maxsplit=2)
        if int(parent) == pid:
            result[int(child)] = command
    return result


def get(url):
    with urllib.request.urlopen(url, timeout=1) as response:
        return json.load(response)


@contextlib.contextmanager
def process(command, **kwargs):
    with subprocess.Popen(command, **kwargs) as child:
        try:
            yield child
        finally:
            if child.poll() is None:
                child.terminate()
                child.wait(timeout=15)


class KeepRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def database(env, statement):
    if env["DB_CONNECTION"] == "sqlite":
        with sqlite3.connect(env["DB_DATABASE"], timeout=5) as conn:
            return "\n".join(str(row[0]) for row in conn.execute(statement).fetchall())
    return subprocess.check_output(["psql", "-X", "-tA", "-v", "ON_ERROR_STOP=1", "-d", "postgres", "-c", statement],
                                   env=env, text=True).strip()


def upload_restore_fixture(origin, session, request, token, issue):
    project, issue_id = issue
    path = f"/api/assets/v2/workspaces/demo-example/projects/{project}/issues/{issue_id}/attachments/"
    content = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j908AAAAASUVORK5CYII=")
    issued = request(path, {"name": "restore.png", "type": "image/png", "size": len(content), "csrfmiddlewaretoken": token})
    upload = issued["upload_data"]
    assert upload["url"].startswith(origin + "/")
    boundary = uuid.uuid4().hex
    parts = []
    for key, value in upload["fields"].items():
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode())
    parts += [f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="restore.png"\r\nContent-Type: image/png\r\n\r\n'.encode(),
              content, f"\r\n--{boundary}--\r\n".encode()]
    upload_request = urllib.request.Request(upload["url"], data=b"".join(parts), headers={"Content-Type": "multipart/form-data; boundary=" + boundary})
    with session.open(upload_request, timeout=4) as response:
        assert response.status == 204
    request(issued["asset_url"], {"csrfmiddlewaretoken": token}, expected=204, method="PATCH")
    return {"asset_url": issued["asset_url"], "bytes": content, "issue_url": f"/api/workspaces/demo-example/projects/{project}/issues/{issue_id}/"}


def create_wiki_restore_fixture(origin, session, request, token, project, content):
    assert request("/api/workspaces/demo-example/backtask-mode/") == {"enabled": True}
    base = f"/api/workspaces/demo-example/projects/{project}/wiki/"
    created = request(base, {"title": "復元確認", "visibility": "private", "body": "履歴一",
                             "csrfmiddlewaretoken": token}, expected=201)
    page_url = base + created["id"] + "/"
    boundary = uuid.uuid4().hex
    body = (f'--{boundary}\r\nContent-Disposition: form-data; name="file"; filename="map.png"\r\n'
            'Content-Type: image/png\r\n\r\n').encode() + content + f"\r\n--{boundary}--\r\n".encode()
    upload = urllib.request.Request(origin + page_url + "attachments/", data=body,
                                    headers={"Content-Type": "multipart/form-data; boundary=" + boundary,
                                             "X-CSRFToken": token, "Accept": "application/json"})
    with session.open(upload, timeout=5) as response:
        assert response.status == 201
        attachment = json.load(response)
    second = "履歴二\n\n![図](" + attachment["url"] + ")"
    update = request(page_url, {"base_version": 1, "body": second, "csrfmiddlewaretoken": token}, method="PATCH")
    assert update["version"] == 2
    return {"wiki_url": page_url, "wiki_image": attachment["url"], "wiki_body": second}


def exercise_project(origin, env, log, server):
    cookies = CookieJar()
    session = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cookies), KeepRedirect())

    def request(path, data=None, expected=200, method=None):
        req = urllib.request.Request(origin + path, data=None if data is None else json.dumps(data).encode(),
                                     headers={"Content-Type": "application/json", "Accept": "application/json"}, method=method)
        try:
            response = session.open(req, timeout=4)
        except urllib.error.HTTPError as err:
            response = err
        with response:
            raw = response.read()
            assert response.status == expected, (path, response.status, raw[:300])
            if response.status == 302:
                assert "error_" not in response.headers["Location"], response.headers["Location"]
                return None
            return json.loads(raw) if raw else None

    def sql(statement):
        return database(env, statement)

    identity = {"email": "owner@example.test", "password": str(uuid.uuid4()) + "Aa4!", "first_name": "Owner"}
    admin_token = request("/api/instances/admins/csrf/")["csrf_token"]
    request("/api/instances/admins/sign-up/", {**identity, "csrfmiddlewaretoken": admin_token}, expected=302)
    token = request("/auth/get-csrf-token/")["csrf_token"]
    request("/auth/sign-in/", {**identity, "csrfmiddlewaretoken": token}, expected=302)
    owner = request("/api/users/session/")["user"]["id"]
    workspace = request("/api/workspaces/", {"name": "Demo Example", "slug": "demo-example",
                                             "csrfmiddlewaretoken": token}, expected=201)["id"]
    until(lambda: sql(f"SELECT count(*) FROM issues WHERE workspace_id='{workspace}'") == "7")
    seed_counts = {table: int(sql(f"SELECT count(*) FROM {table} WHERE workspace_id='{workspace}'"))
                   for table in ("states", "pages", "module_issues", "project_members", "project_user_properties",
                                 "cycles", "issue_sequences", "issue_activities")}
    assert seed_counts == {"states": 5, "pages": 2, "module_issues": 11, "project_members": 2,
                           "project_user_properties": 2, "cycles": 2, "issue_sequences": 14, "issue_activities": 7}
    assert sql(f"SELECT name FROM states WHERE workspace_id='{workspace}' ORDER BY sequence").splitlines() == ["未対応", "未着手", "進行中", "完了", "中止"]
    deliveries = []
    release_receiver = Event()
    behavior = ["accept"]

    class Receiver(BaseHTTPRequestHandler):
        def do_POST(self):
            body = self.rfile.read(int(self.headers["Content-Length"]))
            deliveries.append((self.headers, body))
            mode, behavior[0] = behavior[0], "accept"
            if mode == "drop":
                self.close_connection = True
                return
            if mode == "hold":
                release_receiver.wait(timeout=12)
            try:
                self.send_response(HTTPStatus.UNPROCESSABLE_ENTITY if mode == "reject" else HTTPStatus.OK)
                self.end_headers()
            except (BrokenPipeError, ConnectionResetError):
                pass

        def log_message(self, *args):
            pass

    with ThreadingHTTPServer(("127.0.0.1", 0), Receiver) as receiver:
        thread = Thread(target=receiver.serve_forever, daemon=True)
        thread.start()
        try:
            hook = uuid.uuid4()
            secret = uuid.uuid4().hex
            target = f"http://127.0.0.1:{receiver.server_port}/events"
            sql(f"INSERT INTO webhooks (created_at,updated_at,id,url,is_active,secret_key,project,issue,module,cycle,"
                f"issue_comment,created_by_id,workspace_id,is_internal,version) VALUES "
                f"(CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,'{hook}','{target}',true,'{secret}',true,false,false,false,false,'{owner}','{workspace}',false,'v1')")
            project = request("/api/workspaces/demo-example/projects/", {"name": "Next Project", "identifier": "NPT",
                                                                        "csrfmiddlewaretoken": token}, expected=201)
            until(lambda: len(deliveries) == 1)
            headers, body = deliveries[0]
            assert hmac.compare_digest(headers["X-Plane-Signature"], hmac.new(secret.encode(), body, hashlib.sha256).hexdigest())
            payload = json.loads(body)
            assert payload["data"]["id"] == project["id"] and payload["activity"]["actor"]["id"] == owner
            assert payload["workspace_id"] == workspace and payload["webhook_id"] == str(hook)
            assert payload["event"] == "project" and payload["action"] == "created"
            receipt = uuid.UUID(headers["X-Plane-Delivery"])
            until(lambda: sql(f"SELECT state FROM laravel_project_webhook_deliveries WHERE id='{receipt}'") == "sent")
            assert sql(f"SELECT count(*) FROM webhook_logs WHERE webhook='{hook}' AND response_status='200'") == "1"
            if "--webhooks" in sys.argv:
                sql(f"UPDATE webhooks SET issue=true,cycle=true,module=true WHERE id='{hook}'")
                base = "/api/workspaces/demo-example/projects/" + project["id"] + "/"
                create = lambda path, data: request(base + path, {**data, "csrfmiddlewaretoken": token}, 201)
                def patch(path, data, status=200):
                    return request(base + path, {**data, "csrfmiddlewaretoken": token}, status, "PATCH")

                def received(index, event, action, state="sent"):
                    until(lambda: len(deliveries) > index)
                    head, raw = deliveries[index]
                    key = str(uuid.UUID(head["X-Plane-Delivery"]))
                    row = json.loads(raw)
                    assert head["X-Plane-Event"] == event and row["event"] == event and row["action"] == action
                    assert row["workspace_id"] == workspace and row["webhook_id"] == str(hook)
                    assert row["activity"]["actor"]["id"] == owner
                    assert hmac.compare_digest(head["X-Plane-Signature"], hmac.new(secret.encode(), raw, hashlib.sha256).hexdigest())
                    until(lambda: sql(f"SELECT state FROM laravel_domain_webhook_deliveries WHERE id='{key}'") == state)
                    return key, row

                def reconcile(key, outcome, expected):
                    done = subprocess.run([PHP, "artisan", "plane:webhook-reconcile", key, outcome], env=env,
                                          cwd=ROOT, capture_output=True, text=True, timeout=6)
                    assert done.returncode == expected, done.stdout

                issue = create("issues/", {"name": "Webhook fixture", "priority": "medium"})
                _, added = received(1, "issue", "created")
                assert added["data"]["id"] == issue["id"] and added["data"]["state"]["group"] == "backlog"
                assert added["data"]["description"] == {} and added["data"]["labels"] == [] and added["data"]["assignees"] == []
                # An interrupted response has an unknown remote outcome. Replay requires explicit reconciliation.
                behavior[0] = "drop"
                patch("issues/" + issue["id"], {"name": "Delivered only after reconciliation"}, 204)
                failed, changed = received(2, "issue", "updated", "uncertain")
                assert changed["activity"]["old_value"] == "Webhook fixture" and changed["activity"]["field"] == "name"
                reconcile(failed, "undelivered", 0)
                repeated, _ = received(3, "issue", "updated")
                assert failed == repeated and deliveries[2][1] == deliveries[3][1]
                # A worker dies after the receiver saw the event but before it returned an HTTP response.
                behavior[0] = "hold"
                cycle = create("cycles/", {"name": "Receiving cycle"})
                crash, added_cycle = received(4, "cycle", "created", "sending")
                reconcile(crash, "accepted", 1)
                worker = next(pid for pid, cmd in children(server.pid).items() if "queue:work" in cmd)
                os.kill(worker, signal.SIGKILL)
                release_receiver.set()
                until(lambda: any(pid != worker and "queue:work" in cmd for pid, cmd in children(server.pid).items()))
                reconcile(crash, "accepted", 0)
                assert added_cycle["data"]["id"] == cycle["id"]
                # Expire only the crashed fixture worker's queue lease. Redelivery must skip the accepted event.
                sql("UPDATE laravel_mail_jobs SET reserved_at=1 WHERE queue='domain' AND reserved_at IS NOT NULL")
                until(lambda: not sql("SELECT id FROM laravel_mail_jobs WHERE queue='domain'"))
                assert len(deliveries) == 5
                module = create("modules/", {"name": "Module ü", "member_ids": [owner]})
                _, added_module = received(5, "module", "created")
                assert added_module["data"]["id"] == module["id"] and added_module["data"]["members"] == [owner]
                create("cycles/" + cycle["id"] + "/cycle-issues", {"issues": [issue["id"]]})
                _, link = received(6, "cycle_issue", "created")
                assert link["data"]["issue"] == issue["id"] and link["data"]["cycle"] == cycle["id"]
                behavior[0] = "reject"
                create("modules/" + module["id"] + "/issues", {"issues": [issue["id"]]})
                _, rejected = received(7, "module_issue", "created", "rejected")
                assert rejected["data"]["module"] == module["id"]
                assert sql(f"SELECT count(*) FROM webhook_logs WHERE webhook='{hook}' AND response_status='422'") == "1"
                print("PASS: issue and planning receipts, confirmed replay, rejected response, crash after receiver acceptance.")
        finally:
            receiver.shutdown()
            thread.join()
    print("PASS: workspace seed graph, native project creation, signed and logged webhook receipt.")
    recovery = None
    if env["DB_CONNECTION"] == "sqlite":
        # Use an existing seeded issue so the recovery gate also runs without --webhooks or --collaboration.
        issue_id = sql(f"SELECT id FROM issues WHERE workspace_id='{workspace}' ORDER BY id LIMIT 1")
        project_id = sql(f"SELECT project_id FROM issues WHERE id='{issue_id}'")
        recovery = upload_restore_fixture(origin, session, request, token, (project_id, issue_id))
        recovery.update(create_wiki_restore_fixture(origin, session, request, token, project_id, recovery["bytes"]))
        recovery.update(owner=owner, issue=issue_id, cookie="; ".join(f"{c.name}={c.value}" for c in cookies))
    if "--collaboration" in sys.argv:
        fixture = json.loads((ROOT / "tests/Runtime/fixtures/v2-page.json").read_text())
        page = sql(f"SELECT id FROM pages WHERE workspace_id='{workspace}' ORDER BY name LIMIT 1")
        # Page creation invokes the codec from a private PHP HTTP process. This must work when
        # Node is installed outside the OS default PATH, independently of the CLI socket process.
        page_project = sql(f"SELECT project_id FROM project_pages WHERE page_id='{page}'")
        page_endpoint = f"/api/workspaces/demo-example/projects/{page_project}/pages/"
        created = request(page_endpoint, {"name": fixture["title"], "description_binary": fixture["snapshot"],
                                          "csrfmiddlewaretoken": token}, expected=201)
        assert created["canonicalReady"] and created["name"] == fixture["title"]
        if env["DB_CONNECTION"] == "sqlite":
            with sqlite3.connect(env["DB_DATABASE"], timeout=5) as conn:
                conn.execute("UPDATE pages SET name=?, description_html=?, description_json=?, description_binary=? WHERE id=?",
                             (fixture["title"], fixture["html"], json.dumps(fixture["json"]), base64.b64decode(fixture["snapshot"]), page))
        else:
            def literal(value):
                data = base64.b64encode(value.encode()).decode()
                return f"convert_from(decode('{data}','base64'),'UTF8')"

            sql(f"UPDATE pages SET name={literal(fixture['title'])}, description_html={literal(fixture['html'])},"
                f"description_json={literal(json.dumps(fixture['json']))}::jsonb,"
                f"description_binary=decode('{fixture['snapshot']}','base64') WHERE id='{page}'")
        options = {"page": page, "owner": owner, "origin": origin, "cookie": "; ".join(f"{c.name}={c.value}" for c in cookies),
                   "saved": str(Path(env["LARAVEL_STORAGE_PATH"]).parent / "offline.bin")}
        def two_clients(parameters):
            collaboration_client(parameters, env)
            # A restored workspace guest can retain an inconsistent project-admin row. The workspace
            # role still caps both admission and live writes to someone else's public project page.
            project_id = sql(f"SELECT project_id FROM project_pages WHERE page_id='{page}'")
            previous_owner = sql(f"SELECT owned_by_id FROM pages WHERE id='{page}'")
            bot = sql(f"SELECT id FROM users WHERE username='bot_user_{workspace}'")
            assert sql(f"SELECT role FROM project_members WHERE member_id='{owner}' AND project_id='{project_id}'") == "20"
            sql(f"UPDATE pages SET owned_by_id='{bot}', access=0 WHERE id='{page}'")
            sql(f"UPDATE workspace_members SET role=5 WHERE member_id='{owner}' AND workspace_id='{workspace}'")
            try:
                sql(f"UPDATE projects SET guest_view_all_features=false WHERE id='{project_id}'")
                collaboration_client({**parameters, "guestScope": "denied"}, env)
                sql(f"UPDATE projects SET guest_view_all_features=true WHERE id='{project_id}'")
                collaboration_client({**parameters, "guestScope": "readonly"}, env)
                assert sql(f"SELECT name FROM pages WHERE id='{page}'") == "Existing wiki title 🚀 + received"
            finally:
                sql(f"UPDATE pages SET owned_by_id='{previous_owner}' WHERE id='{page}'")
                sql(f"UPDATE workspace_members SET role=20 WHERE member_id='{owner}' AND workspace_id='{workspace}'")

        if env["DB_CONNECTION"] == "sqlite":
            two_clients(options)
        else:
            peer_port = free_port()
            with process([PHP, "artisan", "plane:collaboration", "--host=127.0.0.1", f"--port={peer_port}"],
                         cwd=ROOT, env=env, stdout=log, stderr=log) as peer:
                def peer_ready():
                    assert peer.poll() is None, "Standalone WebSocket role exited"
                    with socket.create_connection(("127.0.0.1", peer_port), timeout=1):
                        return True

                until(peer_ready)
                two_clients({**options, "peerOrigin": f"http://127.0.0.1:{peer_port}"})
        assert sql(f"SELECT count(*) FROM page_versions WHERE page_id='{page}' AND owned_by_id='{owner}' "
                   "AND description_html LIKE '%(saved)%' AND description_binary IS NOT NULL "
                   "AND updated_at > last_saved_at AND last_saved_at = created_at") == "1"
        if env["DB_CONNECTION"] == "sqlite":
            timestamp = sql(f"SELECT last_saved_at FROM page_versions WHERE page_id='{page}' AND owned_by_id='{owner}'")
            assert re.fullmatch(r"\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}", timestamp), timestamp
        collaboration_client({**options, "checkAccess": True}, env)
        assert sql(f"SELECT name FROM pages WHERE id='{page}'") == "Existing wiki title 🚀 + received"
        assert "Updated " in sql(f"SELECT description_html FROM pages WHERE id='{page}'")
        return options, recovery
    return None, recovery


def collaboration_client(options, env):
    subprocess.run(["node", str(ROOT / "tests/Runtime/collaboration-client.mjs")], cwd=ROOT,
                   input=json.dumps(options), text=True, check=True, timeout=45, env=env)


def verify_physical_restore(command, env, log, origin, fixture):
    source_storage = Path(env["LARAVEL_STORAGE_PATH"])
    source = source_storage / "framework/plane"
    backup = source_storage.parent / "cold-backup"
    restored_storage = source_storage.parent / "restored/storage"
    restored = restored_storage / "framework/plane"
    shutil.copytree(source, backup)
    shutil.copytree(backup, restored)
    for name in ["database.sqlite", "app.key"]:
        original, copy = source / name, restored / name
        assert not original.samefile(copy)
        assert hashlib.sha256(original.read_bytes()).digest() == hashlib.sha256(copy.read_bytes()).digest()
        assert stat.S_IMODE(copy.stat().st_mode) == 0o600
    assert any(f.is_file() for f in (restored / "assets").rglob("*"))
    for path in ["logs", "framework/views"]:
        (restored_storage / path).mkdir(parents=True, exist_ok=True)
    # The restore must find both data and key through the installation's default paths.
    restore_env = {k: v for k, v in env.items() if not k.startswith(("DB_", "PG")) and k not in ("APP_KEY", "PLANE_STORAGE_PATH")}
    restore_env["LARAVEL_STORAGE_PATH"] = str(restored_storage)
    restore_env["APP_CONFIG_CACHE"] = str(restored_storage / "framework/config-cache.php")
    # Laravel searches the checkout for .env. Give the restored server and its descendants
    # a unique empty dotenv file so even a configured developer checkout cannot supply DB credentials.
    with tempfile.NamedTemporaryFile(prefix=".env.plane-restore-", dir=ROOT) as dotenv:
        restore_env["APP_ENV"] = Path(dotenv.name).name[len(".env."):]
        with process(command, cwd=ROOT, env=restore_env, stdout=log, stderr=log):
            until(lambda: get(origin + "/health") == {"status": "OK"})
            headers = {"Cookie": fixture["cookie"], "Accept": "application/json"}
            def read(path):
                with urllib.request.urlopen(urllib.request.Request(origin + path, headers=headers), timeout=4) as response:
                    assert response.status == 200
                    return response.read()

            assert json.loads(read("/api/users/session/"))["user"]["id"] == fixture["owner"]
            assert json.loads(read(fixture["issue_url"]))["id"] == fixture["issue"]
            assert read(fixture["asset_url"]) == fixture["bytes"]
            assert json.loads(read(fixture["wiki_url"]))["body"] == fixture["wiki_body"]
            history = json.loads(read(fixture["wiki_url"] + "versions/"))
            assert [(v["version"], v["body"]) for v in history] == [(2, fixture["wiki_body"]), (1, "履歴一")]
            assert read(fixture["wiki_image"]) == fixture["bytes"]
            for url in (fixture["asset_url"], fixture["wiki_url"], fixture["wiki_image"]):
                try:
                    urllib.request.urlopen(origin + url, timeout=4)
                except urllib.error.HTTPError as err:
                    assert err.code in (401, 403, 404)
                    err.close()
                else:
                    raise AssertionError("Anonymous requester read restored private content")
    print("PASS: cold SQLite restore preserved session, issue, private Wiki, both revisions, and both private attachment byte streams.")


def exercise(env, log, relay_url):
    port = free_port()
    command = [PHP, "artisan", "serve", "--host=127.0.0.1", f"--port={port}", "--no-reload"]
    origin = f"http://127.0.0.1:{port}"
    env.update(APP_URL=origin, WEB_URL=origin, WEBHOOK_ALLOWED_IPS="127.0.0.1/32")
    endpoint = origin + "/health"
    with process(command, cwd=ROOT, env=env, stdout=log, stderr=log) as server:
        def ready():
            assert server.poll() is None, "Launcher exited during startup"
            return get(endpoint) == {"status": "OK"}

        until(ready)
        # The supervisor lock covers the installation even when the other port is free.
        other = [*command[:-2], f"--port={free_port()}", "--no-reload"]
        duplicate = subprocess.run(other, cwd=ROOT, env=env, capture_output=True, text=True, timeout=8)
        assert duplicate.returncode and "lock" in duplicate.stdout, duplicate.stdout

        if env["DB_CONNECTION"] == "sqlite":
            fixture = Path(env["LARAVEL_STORAGE_PATH"]).parent
            # Retain the same LARAVEL_STORAGE_PATH to catch accidental cross-installation locks.
            isolated_env = {**env, "PLANE_STORAGE_PATH": str(fixture / "second-plane"), "DB_DATABASE": str(fixture / "second.sqlite")}
            second_port = free_port()
            second = [*command[:-2], f"--port={second_port}", "--no-reload"]
            with process(second, cwd=ROOT, env=isolated_env, stdout=log, stderr=log) as independent:
                until(lambda: get(f"http://127.0.0.1:{second_port}/health") == {"status": "OK"})
                independent.terminate()
                assert independent.wait(timeout=10) == 0

        def service_pids():
            roles = children(server.pid)
            return roles if any("queue:work" in cmd for cmd in roles.values()) else None

        roles = until(service_pids)
        http = next(pid for pid, cmd in roles.items() if " -S " in cmd)
        descendants = children(http)
        assert len(descendants) >= 2
        worker = next(pid for pid, cmd in roles.items() if "queue:work" in cmd)
        original_worker = worker
        os.kill(worker, signal.SIGKILL)
        until(lambda: any(pid != worker and "queue:work" in cmd for pid, cmd in children(server.pid).items()))
        assert ready()

        event_id = uuid.uuid4()
        recipient = f"notice-{event_id}@example.test"
        database(env, f"INSERT INTO laravel_account_notices (id,kind,recipient,site) "
                 f"VALUES ('{event_id}', 'activated', '{recipient}', 'http://127.0.0.1:{port}')")

        def delivered():
            messages = get(relay_url + "/api/v1/messages")["messages"]
            return [m for m in messages if any(to["Address"] == recipient for to in m["To"])]

        collaboration, recovery = exercise_project(origin, env, log, server)
        messages = until(delivered, timeout=80)
        assert len(messages) == 1
        message_id = messages[0]["MessageID"].strip("<>")
        assert re.fullmatch(r"[a-f0-9]{64}@plane\.local", message_id), message_id
        receipt = message_id.split("@", 1)[0]

        until(lambda: database(env, f"SELECT state FROM laravel_mail_deliveries WHERE id='{receipt}'") == "sent")
        assert not database(env, f"SELECT id FROM laravel_account_notices WHERE id='{event_id}'")
        assert not database(env, "SELECT id FROM laravel_mail_jobs")
        pids = {*children(server.pid), *descendants, original_worker}
        # Make the server actively close a TCP connection immediately before restarting on this same port.
        with socket.create_connection(("127.0.0.1", port), timeout=5) as client:
            client.sendall(b"GET /health HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n")
            reply = bytearray()
            while chunk := client.recv(4096):
                reply.extend(chunk)
            assert b"200 OK" in reply
        server.send_signal(signal.SIGINT)
        assert server.wait(timeout=15) == 0
        for pid in pids:
            try:
                os.kill(pid, 0)
            except ProcessLookupError:
                continue
            raise AssertionError(f"Service process survived shutdown: {pid}")

    with socket.socket() as sock:
        assert sock.connect_ex(("127.0.0.1", port)) != 0
    # Laravel's testing environment changes its default signal registrations. Real services
    # must still clean up when a test harness (or process manager) sends TERM.
    with process(command, cwd=ROOT, env={**env, "APP_ENV": "testing"}, stdout=log, stderr=log) as term_server:
        until(lambda: get(endpoint) == {"status": "OK"})
        if collaboration:
            collaboration_client({**collaboration, "resume": True}, env)
        term_roles = children(term_server.pid)
        assert len(term_roles) == 3
        http = next(pid for pid, command in term_roles.items() if " -S " in command)
        all_pids = {*term_roles, *children(http)}
        term_server.terminate()
        assert term_server.wait(timeout=15) == 0
        for pid in all_pids:
            try:
                os.kill(pid, 0)
            except ProcessLookupError:
                continue
            raise AssertionError(f"Service process survived SIGTERM: {pid}")
    if recovery:
        verify_physical_restore(command, env, log, origin, recovery)
    print("PASS: private HTTP pool, installation lock, worker recovery, scheduled SMTP receipt, shutdown.")


def main():
    with tempfile.TemporaryDirectory(prefix="plane-serve-", dir="/tmp") as tmp:
        fixture = Path(tmp)
        for path in ("storage/logs", "storage/framework/views"):
            (fixture / path).mkdir(parents=True)
        pg_port, smtp_port, inbox_port = (free_port() for _ in range(3))
        env = {
            **os.environ, "PLANE_RUNTIME": "native", "APP_KEY": "base64:" + base64.b64encode(os.urandom(32)).decode(),
            "LARAVEL_STORAGE_PATH": str(fixture / "storage"), "DB_CONNECTION": "pgsql", "DB_URL": "",
            "PGHOST": tmp, "PGPORT": str(pg_port), "PGUSER": "plane", "DB_HOST": tmp, "DB_PORT": str(pg_port),
            "DB_DATABASE": "postgres", "DB_USERNAME": "plane", "SKIP_ENV_VAR": "0", "EMAIL_USE_TLS": "0",
            "EMAIL_USE_SSL": "0", "EMAIL_HOST": "127.0.0.1", "EMAIL_PORT": str(smtp_port),
            "PLANE_DOCUMENT_CODEC": os.environ.get("PLANE_DOCUMENT_CODEC", str(ROOT / "native/document-codec/target/release/plane-document-codec")),
            "EMAIL_HOST_USER": "", "EMAIL_HOST_PASSWORD": "", "PGDATABASE": "postgres",
        }
        pg = ["pg_ctl", "-D", str(fixture / "pg")]
        suite_log = fixture / "serve.log"
        with suite_log.open("ab", buffering=0) as log:
            sqlite = "--sqlite" in sys.argv
            if sqlite:
                local = fixture / "storage/framework/plane"
                env.update(DB_CONNECTION="sqlite", APP_KEY="", PLANE_STORAGE_PATH=str(local), DB_DATABASE=str(local / "database.sqlite"),
                           PLANE_ASSET_DISK="local",
                           PLANE_DOCUMENT_CODEC=str(ROOT / "scripts/document-codec.mjs"))
            else:
                subprocess.run(["initdb", "-A", "trust", "--no-locale", "-E", "UTF8", "-U", "plane",
                                "-D", str(fixture / "pg")], env=env, stdout=log, check=True)
                subprocess.run([*pg, "-l", str(fixture / "pg.log"), "-o", f"-k {tmp} -p {pg_port} -h ''", "-w", "start"],
                               env=env, stdout=log, check=True)
            try:
                if not sqlite:
                    subprocess.run([PHP, "artisan", "migrate", "--seed", "--force"], cwd=ROOT, env=env, stdout=log, check=True)
                with process(["mailpit", "--listen", f"127.0.0.1:{inbox_port}", "--smtp", f"127.0.0.1:{smtp_port}",
                              "--database", str(fixture / "mail.db")], cwd=fixture, stdout=log, stderr=log):
                    exercise(env, log, f"http://127.0.0.1:{inbox_port}")
            except BaseException:
                with contextlib.suppress(Exception):
                    print(database(env, "SELECT substr(exception, 1, 260) FROM laravel_mail_failed_jobs"))
                print(suite_log.read_text(errors="replace")[-4000:])
                raise
            finally:
                if not sqlite:
                    subprocess.run([*pg, "-m", "fast", "-w", "stop"], env=env, stdout=log, check=True)


if __name__ == "__main__":
    main()
