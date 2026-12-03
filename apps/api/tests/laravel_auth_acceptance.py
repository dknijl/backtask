# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

"""Run against a disposable installation with open signup, a Laravel mail worker and Mailpit."""

import argparse
import re
import secrets
import time
from urllib.parse import parse_qs, urlsplit
from uuid import uuid4

import requests


def form(browser, origin, path, fields):
    csrf = browser.get(origin + "/auth/get-csrf-token/", timeout=5)
    assert csrf.status_code == 200, f"CSRF request returned {csrf.status_code}"
    token = csrf.json()["csrf_token"]
    response = browser.post(
        origin + path,
        data={"csrfmiddlewaretoken": token, **fields},
        headers={"Origin": origin, "Referer": origin + "/"},
        allow_redirects=False,
        timeout=10,
    )
    assert response.status_code == 302, f"Form returned {response.status_code}"
    return parse_qs(urlsplit(response.headers["Location"]).query)


def current(browser, origin):
    response = browser.get(origin + "/api/users/session/", timeout=5)
    assert response.status_code == 200, f"Session check returned {response.status_code}"
    return response.json().get("user")


def receive(inbox, email, subject_fragment):
    deadline = time.monotonic() + 25
    while time.monotonic() < deadline:
        result = requests.get(inbox + "/api/v1/search", params={"query": "to:" + email}, timeout=5)
        result.raise_for_status()
        for message in result.json()["messages"]:
            if subject_fragment in message["Subject"] and any(r["Address"] == email for r in message["To"]):
                detail = requests.get(inbox + "/api/v1/message/" + message["ID"], timeout=5)
                detail.raise_for_status()
                return detail.json()["Text"]
        time.sleep(0.3)
    raise AssertionError("Auth mail did not reach the local test inbox")


def exercise(origin, inbox, surface, rollback_origin=None):
    prefix = "/auth/" if surface == "web" else "/auth/spaces/"
    email = f"acceptance-{uuid4().hex}@plane.example"
    password, replacement = secrets.token_urlsafe(30), secrets.token_urlsafe(30)
    with requests.Session() as browser, requests.Session() as revoked:
        assert "error_code" not in form(browser, origin, prefix + "sign-up/", {"email": email, "password": password})
        account = current(browser, origin)
        assert account and account["email"] == email and browser.cookies.get("plane_user_session")
        revoked.cookies.update(browser.cookies)

        forgot = browser.post(origin + prefix + "forgot-password/", json={"email": email}, timeout=10)
        assert forgot.status_code == 200, f"Recovery request returned {forgot.status_code}"
        reset_text = receive(inbox, email, "new password")
        link = urlsplit(re.search(r"https?://[^\s<>]+", reset_text).group())
        assert link.netloc == urlsplit(origin).netloc
        assert link.path.rstrip("/") == ("/spaces" if surface == "space" else "") + "/accounts/reset-password"
        query = parse_qs(link.query)
        reset_path = prefix + "reset-password/" + query["uidb64"][0] + "/" + query["token"][0] + "/"
        assert "error_code" not in form(browser, origin, reset_path, {"password": replacement})
        assert current(revoked, origin) is None
        assert "error_code" in form(browser, origin, reset_path, {"password": password})
        assert "error_code" in form(browser, origin, prefix + "sign-in/", {"email": email, "password": password})
        assert "error_code" not in form(browser, origin, prefix + "sign-in/", {"email": email, "password": replacement})
        assert current(browser, origin)["id"] == account["id"]

        form(browser, origin, prefix + "sign-out/", {})
        assert current(browser, origin) is None
        challenge = browser.post(origin + prefix + "magic-generate/", json={"email": email}, timeout=10)
        assert challenge.status_code == 200, f"Magic challenge returned {challenge.status_code}"
        code = re.search(r"\b\d{8}\b", receive(inbox, email, "unique Plane login code")).group()
        assert "error_code" not in form(browser, origin, prefix + "magic-sign-in/", {"email": email, "code": code})
        assert current(browser, origin)["id"] == account["id"]
        target = f"updated-{uuid4().hex}@plane.example"
        csrf = browser.get(origin + "/auth/get-csrf-token/", timeout=5).json()["csrf_token"]
        headers = {"X-CSRFToken": csrf, "Origin": origin, "Referer": origin + "/"}
        change = origin + "/api/users/me/email/"
        issued = browser.post(change + "generate-code/", json={"email": target}, headers=headers, timeout=5)
        assert issued.status_code == 200, f"Email verification request returned {issued.status_code}"
        proof = re.search(r"\b\d{6}\b", receive(inbox, target, "Verify your new email")).group()
        changed = browser.patch(change, json={"email": target, "code": proof}, headers=headers, timeout=5)
        assert changed.status_code == 200, f"Email change returned {changed.status_code}"
        assert changed.json()["id"] == account["id"] and changed.json()["email"] == target
        assert changed.json()["is_email_verified"] and current(browser, origin) is None
        for address in (email, target):
            receive(inbox, address, "address successfully updated")
        signed_in = form(browser, origin, prefix + "sign-in/", {"email": target, "password": replacement})
        assert "error_code" not in signed_in
        assert current(browser, origin)["id"] == account["id"]
        if rollback_origin:
            with requests.Session() as previous:
                previous.cookies.update(browser.cookies)
                assert current(previous, rollback_origin) is None
                fields = {"email": target, "password": replacement}
                assert "error_code" not in form(previous, rollback_origin, prefix + "sign-in/", fields)
                assert current(previous, rollback_origin)["id"] == account["id"]
    print(f"{surface}: signup, reset, revocation, magic sign-in and verified email change passed")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--origin", required=True, help="Plane's public test origin")
    parser.add_argument("--mailpit", required=True, help="Mailpit's HTTP API origin")
    parser.add_argument("--rollback-origin", help="Django-driver test endpoint sharing the same disposable database")
    args = parser.parse_args()
    for surface in ("web", "space"):
        exercise(args.origin.rstrip("/"), args.mailpit.rstrip("/"), surface, args.rollback_origin)
