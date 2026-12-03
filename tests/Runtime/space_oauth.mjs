// Copyright (c) 2023-present Plane Software, Inc. and contributors
// SPDX-License-Identifier: AGPL-3.0-only

import assert from "node:assert/strict";
import { existsSync } from "node:fs";
import { chromium } from "playwright-core";

let input = "";
for await (const chunk of process.stdin) input += chunk;
const { origin, provider, webPassword, spacePassword, anchor, issue } = JSON.parse(input);
const channel = process.env.PLANE_TEST_BROWSER_CHANNEL || (existsSync("/Applications/Google Chrome.app") ? "chrome" : undefined);
const browser = await chromium.launch({ channel });

async function authorizeGitea(page, entry, destination, username, password, email) {
  const start = page.waitForResponse(r => new URL(r.url()).pathname === entry);
  await page.getByRole("button", { name: /with Gitea$/ }).click();
  const auth = new URL((await start).headers().location);
  assert.equal(auth.origin, provider);
  assert.equal(auth.pathname, "/login/oauth/authorize");
  assert.equal(auth.searchParams.get("redirect_uri"), origin + "/auth/gitea/callback/");
  assert.equal(auth.searchParams.get("code_challenge_method"), "S256");

  const form = page.locator("form").filter({ has: page.locator("input[name=user_name]") });
  await form.locator("input[name=user_name]").fill(username);
  await form.locator("input[name=password]").fill(password);
  const consent = page.locator("form").filter({ has: page.locator("input[name=client_id]") });
  const callback = page.waitForResponse(r => new URL(r.url()).origin === origin && new URL(r.url()).pathname === "/auth/gitea/callback/");
  await form.locator("button[type=submit]").click();
  // A returning Gitea user may have already approved this application.
  const authorize = consent.locator('button[name=granted][value=true]');
  const needsConsent = await Promise.race([authorize.waitFor().then(() => true), callback.then(() => false)]);
  if (needsConsent) await authorize.click();
  const returned = await callback;
  assert.equal(returned.status(), 302);
  assert.equal(returned.headers().location, destination);
  await page.waitForURL(destination);
  const session = await (await page.context().request.get("/api/users/session/")).json();
  assert.equal(session.user.email, email);
  assert.equal((await (await page.context().request.get("/api/instances/admins/session/")).json()).is_authenticated, false);
  return session.user.id;
}

try {
  const web = await browser.newContext({ locale: "ja-JP", baseURL: origin });
  const profile = await web.newPage();
  await profile.goto(origin + "/settings/profile");
  await authorizeGitea(profile, "/auth/gitea/", origin + "/settings/profile", "fixture", webPassword, "gitea-member@example.test");
  await profile.locator('[name=email]').waitFor();
  await web.close();
  console.log("PASS: Web Gitea button, real callback, original profile and authenticated member.");

  const visitor = await browser.newContext({ locale: "ja-JP", baseURL: origin });
  const page = await visitor.newPage();
  page.setDefaultTimeout(12000);
  const board = "/spaces/issues/" + anchor + "/?board=kanban&peekId=" + issue;
  const absolute = origin + board;
  const api = "/api/public/anchor/" + anchor + "/issues/" + issue + "/votes/";
  assert.equal((await (await visitor.request.get("/api/users/session/")).json()).is_authenticated, false);
  await page.goto(absolute);
  await page.getByRole("link", { name: "ログイン", exact: true }).first().click();
  assert.equal(new URL(page.url()).searchParams.get("next_path"), board);

  const actor = await authorizeGitea(page, "/auth/spaces/gitea/", absolute, "space-participant", spacePassword, "space-participant@example.test");
  const detail = page.getByRole("dialog");
  await detail.getByRole("heading", { name: "Public issue for provider feedback" }).waitFor();
  const vote = detail.locator("section:has(> h3) button[aria-pressed]").first();
  const [receipt] = await Promise.all([
    page.waitForResponse(r => new URL(r.url()).pathname === api && r.request().method() === "POST"),
    vote.click(),
  ]);
  assert.equal(receipt.status(), 201);
  assert.equal((await receipt.json()).actor, actor);
  await page.reload();
  await detail.locator('section:has(> h3) button[aria-pressed=true]').first().waitFor();
  console.log("PASS: Space Gitea button, real consent and PKCE callback, preserved board/issue, persisted public vote and Admin isolation.");
} finally {
  await browser.close();
}
