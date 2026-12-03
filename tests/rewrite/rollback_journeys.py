# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.
"""The two sequential writers and the data they must see at rollback."""

from hashlib import sha256
import secrets
from urllib.parse import parse_qs, urlsplit
from uuid import UUID

import requests

SLUG = "rewrite-fixture"
BASE = f"/api/workspaces/{SLUG}/"
PROJECT = str(UUID(int=20))
PROJECT_API = f"{BASE}projects/{PROJECT}/"
EXTERNAL_ISSUES = f"/api/v1/workspaces/{SLUG}/projects/{PROJECT}/work-items/"
OWNER = "owner@example.test"
MEMBER = "rollback-member@example.test"
INVITED = "rollback-invited@example.test"
ORIGINAL = "synthetic-fixture-password"
FILE = "Post-cutover attachment\n切り戻し後の添付\n".encode()


class Site:
    def __init__(self, origin):
        self.origin = origin
        self.session = requests.Session()
        self.session.trust_env = False

    def response(self, method, path, expected=200, **kwargs):
        response = self.session.request(method, self.origin + path, timeout=10, allow_redirects=False, **kwargs)
        assert response.status_code == expected, (method, path, response.status_code, response.text[:400])
        return response

    def json(self, method, path, payload=None, expected=200):
        response = self.response(method, path, expected, json=payload)
        return response.json() if response.content else None

    def credentials(self, email, password, *, signup=False, accepted=True):
        self.csrf()
        action = "sign-up" if signup else "sign-in"
        response = self.response(
            "POST",
            f"/auth/{action}/",
            302,
            data={
                "email": email,
                "password": password,
                "csrfmiddlewaretoken": self.token,
                "next_path": "/settings/profile",
            },
        )
        assert ("error_" not in response.headers["Location"]) == accepted, (action, accepted)
        session = self.json("GET", "/api/users/session/")
        assert session["is_authenticated"] == accepted
        if accepted:
            assert session["user"]["email"] == email
            # Django rotates its CSRF cookie on a successful authentication.
            self.csrf()
            return session["user"]["id"]

    def csrf(self):
        self.token = self.json("GET", "/auth/get-csrf-token/")["csrf_token"]
        self.session.headers.update({"X-CSRFToken": self.token, "Referer": self.origin + "/", "Origin": self.origin})


def native_writes(origin, hook_url, fixture, collaboration):
    admin, writer = Site(origin), Site(origin)
    admin.credentials(OWNER, ORIGINAL)
    old, new = (secrets.token_urlsafe(24) + "A4!" for _ in range(2))
    actor = writer.credentials(MEMBER, old, signup=True)
    writer.json("POST", "/auth/change-password/", {"old_password": old, "new_password": new})
    writer = Site(origin)
    assert writer.credentials(MEMBER, new) == actor
    admin.json("POST", BASE + "members/", {"email": MEMBER, "role": 15}, expected=201)
    admin.json("POST", PROJECT_API + "members/", {"members": [{"member_id": actor, "role": 15}]}, expected=201)
    hook = admin.json(
        "POST",
        BASE + "webhooks/",
        {
            "url": hook_url,
            "issue": True,
            "issue_comment": False,
            "project": False,
            "cycle": False,
            "module": False,
        },
        expected=201,
    )
    board = admin.json("POST", PROJECT_API + "project-deploy-boards/", {})
    grant = writer.json("POST", "/api/users/api-tokens/", {"label": "Handoff verification"}, expected=201)
    external = Site(origin)
    external.session.headers["X-Api-Key"] = grant["token"]
    issue = external.json(
        "POST",
        EXTERNAL_ISSUES,
        {
            "name": "切替後の課題",
            "description_html": "<p>Created after cutover</p>",
            "priority": "high",
        },
        expected=201,
    )
    path = PROJECT_API + "issues/" + issue["id"] + "/"
    comment = writer.json("POST", path + "comments/", {"comment_html": "<p>切替後のコメント</p>"}, expected=201)
    assets = f"/api/assets/v2/workspaces/{SLUG}/projects/{PROJECT}/issues/{issue['id']}/attachments/"
    grant = writer.json("POST", assets, {"name": "移行.txt", "type": "text/plain", "size": len(FILE)})
    upload = grant["upload_data"]
    assert upload["url"].startswith(origin + "/")
    res = writer.session.post(
        upload["url"], data=upload["fields"], files={"file": ("移行.txt", FILE, "text/plain")}, timeout=10
    )
    assert res.status_code == 204, (res.status_code, res.text[:180])
    asset_path = assets + grant["asset_id"] + "/"
    writer.response("PATCH", asset_path, 204)
    assert writer.session.get(origin + asset_path, timeout=8).content == FILE
    page = writer.json(
        "POST", PROJECT_API + "pages/", {"description_binary": fixture["snapshot"], "access": 1}, expected=201
    )
    collaboration(
        {
            "page": page["id"],
            "owner": actor,
            "slug": SLUG,
            "origin": origin,
            "cookie": "; ".join(f"{c.name}={c.value}" for c in writer.session.cookies),
        }
    )
    page_path = PROJECT_API + "pages/" + page["id"] + "/"
    updated = writer.json("GET", page_path)
    assert updated["name"].endswith(" + received + offline") and "(saved)" in updated["description_html"]
    digest = sha256(writer.response("GET", page_path + "description/").content).hexdigest()
    invitee_password = secrets.token_urlsafe(25) + "A4!"
    Site(origin).credentials(INVITED, invitee_password, signup=True)
    # Django can take over a pending invitation only if it has no native expiry.
    assert admin.json("GET", BASE + "backtask-mode/") == {"enabled": True}
    admin.json("PATCH", BASE + "backtask-mode/", {"enabled": False})
    admin.json("POST", BASE + "invitations/", {"emails": [{"email": INVITED, "role": 15}]})
    admin.json("PATCH", BASE + "backtask-mode/", {"enabled": True})
    wiki = writer.json(
        "POST",
        PROJECT_API + "wiki/",
        {"title": "切り戻し検証", "visibility": "private", "body": "追記前"},
        expected=201,
    )
    writer.json("PATCH", PROJECT_API + "wiki/" + wiki["id"] + "/", {"base_version": 1, "body": "追加テーブルの二版"})
    return dict(
        actor=actor,
        api_key=external.session.headers["X-Api-Key"],
        old_password=old,
        password=new,
        invitee_password=invitee_password,
        issue=issue["id"],
        sequence=issue["sequence_id"],
        comment=comment["id"],
        page=page["id"],
        page_sha256=digest,
        asset=grant["asset_id"],
        asset_path=asset_path,
        hook=hook["id"],
        anchor=board["anchor"],
        wiki=wiki["id"],
    )


def legacy_reads(origin, data, invitation_url, object_origin):
    viewer, outsider = Site(origin), Site(origin)
    outsider.credentials(MEMBER, data["old_password"], accepted=False)
    assert viewer.credentials(MEMBER, data["password"]) == data["actor"]
    issue = PROJECT_API + "issues/" + data["issue"] + "/"
    assert viewer.json("GET", issue)["name"] == "切替後の課題"
    external = Site(origin)
    external.session.headers["X-Api-Key"] = data["api_key"]
    assert external.json("GET", EXTERNAL_ISSUES + data["issue"] + "/")["sequence_id"] == data["sequence"]
    external.session.headers["X-Api-Key"] = "fixture-key-guest"
    external.response("GET", EXTERNAL_ISSUES + data["issue"] + "/", 404)
    notes = viewer.json("GET", issue + "comments/")
    assert any(c["id"] == data["comment"] and "切替後のコメント" in c["comment_html"] for c in notes)
    outsider.response("GET", issue, expected=401)
    public = outsider.json("GET", f"/api/public/anchor/{data['anchor']}/issues/{data['issue']}/")
    assert public["id"] == data["issue"] and public["name"] == "切替後の課題"
    page = PROJECT_API + "pages/" + data["page"] + "/"
    info = viewer.json("GET", page)
    assert info["name"].endswith(" + received + offline") and "(saved)" in info["description_html"]
    assert sha256(viewer.response("GET", page + "description/").content).hexdigest() == data["page_sha256"]
    link = viewer.response("GET", data["asset_path"], 302).headers["Location"]
    assert link.startswith(object_origin + "/")
    confirmed = requests.get(link, timeout=8)
    assert confirmed.status_code == 200 and confirmed.content == FILE
    invitation = parse_qs(urlsplit(invitation_url).query)["invitation_id"][0]
    invite = outsider.json("GET", BASE + f"invitations/{invitation}/join/")
    assert invite and invite["workspace"]["slug"] == SLUG
    assert "token" not in invite
    recipient = Site(origin)
    recipient.credentials(INVITED, data["invitee_password"])
    proof = parse_qs(urlsplit(invitation_url).fragment)["token"][0]
    recipient.json("POST", BASE + f"invitations/{invitation}/join/", {"token": proof, "accepted": True})
    assert any(w["slug"] == SLUG for w in recipient.json("GET", "/api/users/me/workspaces/"))
    recipient.response("GET", page, expected=403)
    recipient.response("GET", data["asset_path"], expected=403)
    return invitation
