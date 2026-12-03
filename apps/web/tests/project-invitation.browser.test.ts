/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import assert from "node:assert/strict";
import test from "node:test";
import { chromium } from "playwright-core";

test("the invited member signs in from the emailed project link and accepts it", async (context) => {
  const web = process.env.PLANE_TEST_WEB_URL;
  const inbox = process.env.PLANE_TEST_MAILPIT_URL;
  const email = process.env.PLANE_TEST_MEMBER_EMAIL;
  const password = process.env.PLANE_TEST_MEMBER_PASSWORD;
  assert.ok(web && inbox && email && password, "Supply the local site, Mailpit and the disposable invitee credentials");
  const browser = await chromium.launch({ channel: process.env.PLANE_TEST_BROWSER_CHANNEL });
  context.after(() => browser.close());
  const page = await browser.newPage();
  const search = new URL("/api/v1/search", inbox);
  search.searchParams.set("query", "to:" + email);
  const { messages } = await (await page.request.get(search.href)).json();
  assert.equal(messages.length, 1, "The fixture recipient should have one invitation");
  const mail = await (await page.request.get(new URL("/api/v1/message/" + messages[0].ID, inbox).href)).json();
  const url = String(mail.Text)
    .split(/\s+/)
    .find((word) => word.startsWith(new URL("/project-invitations/", web).href));
  assert.ok(url && new URL(url).hash.startsWith("#token="), "Expected an invitation with a fragment proof");
  assert.ok(!new URL(url).searchParams.has("token"));
  const project = new URL(url).searchParams.get("project_id");
  const slug = new URL(url).searchParams.get("slug");
  await page.goto(url);
  await page.locator("main section button").first().click();
  await page.waitForURL((entry) => entry.pathname === "/" && entry.searchParams.has("next_path"));
  assert.ok(!new URL(page.url()).search.includes("token"));
  await page.locator("#member-email").fill(email);
  await page.locator("form:has(#member-email) button[type=submit]").click();
  await page.locator("#member-password").fill(password);
  await page.locator("form:has(#member-password) button[type=submit]").click();
  await page.waitForURL((entry) => entry.pathname.replace(/\/$/, "") === "/project-invitations");
  const response = page.waitForResponse((r) => r.url().includes("/join/") && r.request().method() === "POST");
  await page.locator("main section button").first().click();
  assert.equal((await response).status(), 200);
  await page.waitForURL((entry) => entry.pathname === "/" + slug + "/projects/" + project + "/issues/");

  const notification = process.env.PLANE_TEST_NOTIFICATION_ID;
  if (notification) {
    const base = new URL(`/api/workspaces/${slug}/users/notifications/${notification}/`, web);
    for (const [path, field] of [
      ["read/", "read_at"],
      ["archive/", "archived_at"],
    ]) {
      const endpoint = new URL(path, base).href;
      const added = await page.request.post(endpoint);
      assert.equal(added.status(), 200);
      assert.ok((await added.json())[field]);
      const removed = await page.request.delete(endpoint);
      assert.equal(removed.status(), 200);
      assert.equal((await removed.json())[field], null);
    }
  }
});
