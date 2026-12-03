# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

"""Run native auth round trips against a temporary Gitea, PostgreSQL cluster, and Mailpit.

Set PLANE_TEST_GITEA to a Gitea binary with embedded templates and SQLite support.
Requires pg_ctl, initdb, PHP, Mailpit, Chromium and the built native frontend.
"""

import base64
from contextlib import ExitStack
import getpass
from html.parser import HTMLParser
from http.cookiejar import CookieJar
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import tempfile
from urllib.error import HTTPError
from urllib.parse import parse_qs, urlencode, urljoin, urlsplit
from urllib.request import HTTPCookieProcessor, Request, build_opener

from serve_acceptance import PHP, ROOT, KeepRedirect, free_port, get, process, until


class Forms(HTMLParser):
    def __init__(self, html):
        super().__init__()
        self.forms = []
        self.current = None
        self.feed(html.decode())

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "form":
            self.current = (attrs.get("action", ""), {})
            self.forms.append(self.current)
        elif tag == "input" and self.current and attrs.get("name"):
            self.current[1][attrs["name"]] = attrs.get("value", "")

    def handle_endtag(self, tag):
        if tag == "form":
            self.current = None

    def select(self, key):
        return next(form for form in self.forms if key in form[1])


class Browser:
    def __init__(self):
        self.session = build_opener(KeepRedirect(), HTTPCookieProcessor(CookieJar()))

    def request(self, url, data=None, json_body=False, headers=None, status=200, method=None):
        headers = {**(headers or {})}
        if data is not None:
            if json_body:
                data = json.dumps(data).encode()
                headers["Content-Type"] = "application/json"
            else:
                data = urlencode(data).encode()
        try:
            response = self.session.open(Request(url, data, headers, method=method), timeout=10)
        except HTTPError as error:
            response = error
        with response:
            body = response.read()
            assert response.status in ([status] if isinstance(status, int) else status), (
                urlsplit(url).path, response.status)
            return body, urljoin(url, response.headers["Location"]) if "Location" in response.headers else None

    def json(self, url, data=None):
        return json.loads(self.request(url, data, json_body=True)[0])


def create_gitea(tmp, gitea, callback, stack, log):
    folder = tmp / "provider"
    folder.mkdir()
    site = f"http://127.0.0.1:{free_port()}"
    ini = folder / "app.ini"
    ini.write_text(f"""APP_NAME = Fixture
RUN_USER = {getpass.getuser()}
RUN_MODE = prod
[security]
INSTALL_LOCK = true
SECRET_KEY = {secrets.token_hex(32)}
INTERNAL_TOKEN = {secrets.token_hex(64)}
[server]
HTTP_ADDR = 127.0.0.1
HTTP_PORT = {urlsplit(site).port}
ROOT_URL = {site}/
APP_DATA_PATH = {folder}/data
DISABLE_SSH = true
OFFLINE_MODE = true
[database]
DB_TYPE = sqlite3
PATH = {folder}/gitea.db
[repository]
ROOT = {folder}/repositories
[service]
DISABLE_REGISTRATION = true
[actions]
ENABLED = false
[mailer]
ENABLED = false
[log]
ROOT_PATH = {folder}/log
""")
    ini.chmod(0o600)
    command = [gitea, "--work-path", str(folder), "--config", str(ini)]
    subprocess.run(command + ["migrate"], stdout=log, stderr=log, check=True)
    password = secrets.token_urlsafe(30)
    email = "gitea-member@example.test"
    subprocess.run(command + ["admin", "user", "create", "--username", "fixture", "--password", password,
                              "--email", email, "--must-change-password=false"], stdout=log, stderr=log, check=True)
    space_password = secrets.token_urlsafe(30)
    subprocess.run(command + ["admin", "user", "create", "--username", "space-participant", "--password", space_password,
                              "--email", "space-participant@example.test", "--must-change-password=false"], stdout=log, stderr=log, check=True)
    stack.enter_context(process(command + ["web"], stdout=log, stderr=log))
    until(lambda: get(site + "/api/v1/version"), timeout=30)
    authorization = base64.b64encode(("fixture:" + password).encode()).decode()
    app = Browser().request(site + "/api/v1/user/applications/oauth2", {
        "name": "Plane acceptance", "redirect_uris": [callback], "confidential_client": True,
    }, json_body=True, headers={"Authorization": "Basic " + authorization}, status=201)[0]
    client = json.loads(app)
    return site, email, password, client["client_id"], client["client_secret"], space_password


def exercise_oauth(origin, provider, email, password):
    browser = Browser()
    _, url = browser.request(origin + "/auth/gitea/?next_path=/settings/profile", status=302)
    assert url.startswith(provider + "/login/oauth/authorize?")
    _, login = browser.request(url, status=303)
    html = browser.request(login)[0]
    action, inputs = Forms(html).select("user_name")
    inputs.update(user_name="fixture", password=password)
    _, target = browser.request(urljoin(login, action or login), inputs, status=[302, 303])
    html = browser.request(target)[0]
    action, fields = Forms(html).select("client_id")
    fields["granted"] = "true"
    _, callback = browser.request(urljoin(target, action or target), fields, status=[302, 303])
    assert callback.startswith(origin + "/auth/gitea/callback/")
    assert "code" in parse_qs(urlsplit(callback).query), (list(fields), parse_qs(urlsplit(callback).query).get("error"))
    _, destination = browser.request(callback, status=302)
    assert destination == origin + "/settings/profile", parse_qs(urlsplit(destination).query).get("error_message")
    assert browser.json(origin + "/api/users/session/")["user"]["email"] == email
    assert browser.json(origin + "/api/instances/admins/session/")["is_authenticated"] is False
    assert "error_code=" in browser.request(callback, status=302)[1]
    return browser


def exercise_browser_oauth(origin, provider, owner, web_password, space_password):
    token = owner.json(origin + "/auth/get-csrf-token/")["csrf_token"]

    def create(path, data, status):
        body, _ = owner.request(origin + path, data, json_body=True, headers={"X-CSRF-TOKEN": token, "Origin": origin},
                                method="POST", status=status)
        return json.loads(body)

    slug = "gitea-public"
    create("/api/workspaces/", {"name": "Published reviews", "slug": slug}, 201)
    project = create(f"/api/workspaces/{slug}/projects/", {"name": "Provider feedback", "identifier": "PUB"}, 201)
    api = f"/api/workspaces/{slug}/projects/{project['id']}/"
    issue = create(api + "issues/", {"name": "Public issue for provider feedback"}, 201)
    board = create(api + "project-deploy-boards/", {"is_votes_enabled": True}, 200)
    data = {"origin": origin, "provider": provider, "webPassword": web_password, "spacePassword": space_password,
            "anchor": board["anchor"], "issue": issue["id"]}
    subprocess.run(["node", "tests/Runtime/space_oauth.mjs"], cwd=ROOT, input=json.dumps(data), text=True, check=True)


def message(inbox, recipient, subject):
    def matching():
        for row in get(inbox + "/api/v1/messages")["messages"]:
            if subject in row["Subject"].lower() and any(to["Address"] == recipient for to in row["To"]):
                return get(inbox + "/api/v1/message/" + row["ID"])
        return None

    return until(matching, timeout=45)


def exercise_mail(origin, inbox, oauth_session, email):
    browser = Browser()
    csrf = browser.json(origin + "/auth/get-csrf-token/")["csrf_token"]
    fields = {"email": email, "csrfmiddlewaretoken": csrf}
    browser.json(origin + "/auth/forgot-password/", fields)
    mail = message(inbox, email, "password")
    link = re.search(r"https?://[^\s]+", mail["Text"]).group()
    assert link.startswith(origin + "/accounts/reset-password/?")
    params = parse_qs(urlsplit(link).query)
    password = secrets.token_urlsafe(30)
    reset = origin + "/auth/reset-password/" + params["uidb64"][0] + "/" + params["token"][0] + "/"
    assert "success=True" in browser.request(reset, {**fields, "password": password}, status=302)[1]
    assert "INVALID_PASSWORD_TOKEN" in browser.request(reset, {**fields, "password": password}, status=302)[1]
    assert oauth_session.json(origin + "/api/users/session/")["is_authenticated"] is False
    browser.request(origin + "/auth/sign-in/", {**fields, "password": password}, status=302)
    assert browser.json(origin + "/api/users/session/")["user"]["email"] == email
    guest = Browser()
    fields = {"email": "magic-member@example.test", "csrfmiddlewaretoken": guest.json(origin + "/auth/get-csrf-token/")["csrf_token"]}
    assert guest.json(origin + "/auth/spaces/email-check/", fields) == {"existing": False, "status": "MAGIC_CODE"}
    assert guest.json(origin + "/auth/spaces/magic-generate/", fields) == {"key": "magic_" + fields["email"]}
    mail = message(inbox, fields["email"], "unique plane login code")
    fields["code"] = re.search(r"\b\d{8}\b", mail["Text"]).group()
    board_path = "/spaces/issues/local-board/?board=kanban"
    _, destination = guest.request(origin + "/auth/spaces/magic-sign-up/", {**fields, "next_path": board_path}, status=302)
    assert destination == origin + board_path
    assert guest.json(origin + "/api/users/session/")["user"]["email"] == fields["email"]
    assert "EXPIRED_MAGIC_CODE" in guest.request(origin + "/auth/magic-sign-in/", fields, status=302)[1]
    password = secrets.token_urlsafe(30)
    updated = guest.json(origin + "/auth/set-password/", {**fields, "password": password})
    assert updated["is_password_autoset"] is False
    replacement = secrets.token_urlsafe(30)
    assert guest.json(origin + "/auth/change-password/", {**fields, "old_password": password,
                                                           "new_password": replacement})["message"]
    new_email = "verified@example.test"
    target = {**fields, "email": new_email, "queue_mail": False}
    issued = guest.json(origin + "/api/users/me/email/generate-code/", target)
    assert list(issued) == ["message"]
    proof = message(inbox, new_email, "verify your new email")
    target["code"] = re.search(r"\b\d{6}\b", proof["Text"]).group()
    body, _ = guest.request(origin + "/api/users/me/email/", target, json_body=True, method="PATCH")
    assert json.loads(body)["email"] == new_email
    assert guest.json(origin + "/api/users/session/")["is_authenticated"] is False
    message(inbox, fields["email"], "email address successfully updated")
    message(inbox, new_email, "email address successfully updated")
    guest.request(origin + "/auth/sign-in/", {**target, "password": replacement}, status=302)
    assert guest.json(origin + "/api/users/session/")["user"]["id"] == updated["id"]


def main():
    with tempfile.TemporaryDirectory(prefix="plane-identity-", dir="/tmp") as directory, ExitStack() as stack:
        tmp = Path(directory)
        log = stack.enter_context((tmp / "services.log").open("ab", buffering=0))
        origin = f"http://127.0.0.1:{free_port()}"
        provider, email, password, client, secret, space_password = create_gitea(
            tmp, os.environ.get("PLANE_TEST_GITEA", "gitea"), origin + "/auth/gitea/callback/", stack, log)
        smtp, inbox = free_port(), free_port()
        pg_port = str(free_port())
        env = {**os.environ, "APP_ENV": "testing", "PLANE_RUNTIME": "native", "APP_URL": origin, "WEB_URL": origin,
               "APP_KEY": "base64:" + base64.b64encode(secrets.token_bytes(32)).decode(),
               "LARAVEL_STORAGE_PATH": str(tmp / "storage"), "PLANE_STORAGE_PATH": str(tmp / "plane"), "DB_CONNECTION": "pgsql", "DB_URL": "",
               "DB_DATABASE": "postgres", "DB_USERNAME": "plane", "DB_HOST": directory, "DB_PORT": pg_port,
               "PGUSER": "plane", "PGHOST": directory, "PGPORT": pg_port, "SKIP_ENV_VAR": "1",
               "GITEA_HOST": provider, "IS_GITEA_ENABLED": "1", "GITEA_CLIENT_ID": client, "GITEA_CLIENT_SECRET": secret,
               "EMAIL_HOST": "127.0.0.1", "EMAIL_FROM": "Plane <plane@example.test>", "EMAIL_PORT": str(smtp), "EMAIL_USE_TLS": "0", "EMAIL_USE_SSL": "0",
               "ENABLE_MAGIC_LINK_LOGIN": "1", "AUTHENTICATION_RATE_LIMIT": "100/minute"}
        pg = ["pg_ctl", "-D", str(tmp / "pg")]
        for subdir in ("logs", "framework/views"):
            (tmp / "storage" / subdir).mkdir(parents=True)
        def run(argv):
            subprocess.run(argv, cwd=ROOT, env=env, stdout=log, stderr=log, check=True)

        run(["initdb", "-A", "trust", "--no-locale", "-E", "UTF8", "-U", "plane", "-D", str(tmp / "pg")])
        run(pg + ["-l", str(tmp / "pg.log"), "-o", f"-k {tmp} -h '' -p {pg_port}", "-w", "start"])
        stack.callback(run, pg + ["-m", "fast", "-w", "stop"])
        run([PHP, "artisan", "migrate", "--seed", "--force"])
        stack.enter_context(process(["mailpit", "--listen", f"127.0.0.1:{inbox}", "--smtp", f"127.0.0.1:{smtp}"],
                                    stdout=log, stderr=log))
        stack.enter_context(process([PHP, "artisan", "serve", "--host=127.0.0.1", "--no-reload",
                                    "--port=" + str(urlsplit(origin).port)], cwd=ROOT, env=env, stdout=log, stderr=log))
        until(lambda: get(origin + "/health"))
        admin = Browser()
        csrf = admin.json(origin + "/api/instances/admins/csrf/")["csrf_token"]
        admin.request(origin + "/api/instances/admins/sign-up/", {"csrfmiddlewaretoken": csrf, "first_name": "Owner",
                      "email": "owner@example.test", "password": secrets.token_urlsafe(30)}, status=302)
        session = exercise_oauth(origin, provider, email, password)
        print("PASS: Gitea authorization, PKCE callback, member session, Admin isolation and replay rejection.", flush=True)
        exercise_browser_oauth(origin, provider, session, password, space_password)
        exercise_mail(origin, f"http://127.0.0.1:{inbox}", session, email)
        print("PASS: SMTP password reset, session revocation, email magic sign-up, password rotation and verified email change.")


if __name__ == "__main__":
    main()
