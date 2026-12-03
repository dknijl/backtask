/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import assert from "node:assert/strict";
import { randomUUID } from "node:crypto";
import test from "node:test";
import { setTimeout } from "node:timers/promises";
import { chromium, type APIRequestContext } from "playwright-core";

async function emailedCode(request: APIRequestContext, inbox: string, recipient: string, digits: number) {
  const search = new URL("/api/v1/search", inbox);
  search.searchParams.set("query", "to:" + recipient);
  const end = Date.now() + 30000;
  while (Date.now() < end) {
    const messages = (await (await request.get(search.href)).json()).messages as {
      ID: string;
      To: { Address: string }[];
    }[];
    const matching = messages.find((mail) => mail.To.some((to) => to.Address === recipient));
    if (matching) {
      const body = await (await request.get(new URL("/api/v1/message/" + matching.ID, inbox).href)).json();
      const code = String(body.Text).match(new RegExp("\\b[0-9]{" + digits + "}\\b"))?.[0];
      if (code) return code;
    }
    await setTimeout(250);
  }
  throw new Error("Timed out waiting for the disposable account's email");
}

test("a passwordless member sets and rotates a password, then confirms a new address and signs in again", async (context) => {
  const origin = process.env.PLANE_TEST_WEB_URL;
  const inbox = process.env.PLANE_TEST_MAILPIT_URL;
  const email = process.env.PLANE_TEST_DISPOSABLE_AUTOSET_EMAIL;
  assert.ok(
    origin && inbox && email,
    "Supply the Web and Mailpit origins and a disposable onboarded passwordless member"
  );
  const nextEmail = "changed-" + randomUUID() + "@example.test";
  const first = "Pw!" + randomUUID() + "2";
  const next = "Pw!" + randomUUID() + "3";
  const browser = await chromium.launch({ channel: process.env.PLANE_TEST_BROWSER_CHANNEL });
  context.after(() => browser.close());
  const browserContext = await browser.newContext();
  let page = await browserContext.newPage();
  const session = async () =>
    (await page.context().cookies(origin)).find((cookie) => cookie.name === "plane_user_session")?.value;
  const me = new URL("/api/users/me/", origin).href;
  await page.goto(new URL("/?next_path=%2Faccounts%2Fset-password%2F", origin).href);
  await page.locator("#member-email").fill(email);
  await page.locator("form:has(#member-email) button[type=submit]").click();
  const magic = page.locator("#member-code");
  await magic.waitFor();
  await magic.fill(await emailedCode(page.request, inbox, email, 8));
  await Promise.all([
    page.waitForResponse((r) => new URL(r.url()).pathname === "/auth/magic-sign-in/" && r.status() === 302),
    page.locator("form:has(#member-code) button[type=submit]").click(),
  ]);
  await page.waitForLoadState("domcontentloaded");
  const initial = await session();
  assert.ok(initial, "Expected a member session after magic sign-in");

  await page.waitForURL((url) => url.pathname.replace(/\/$/, "") === "/accounts/set-password");
  await page.locator("form #password").fill(first);
  await page.locator("form #confirm_password").fill(first);
  const setResponse = page.waitForResponse((r) => new URL(r.url()).pathname === "/auth/set-password/");
  await page.locator("form:has(#password) button[type=submit]").click();
  assert.equal((await setResponse).status(), 200);
  const setSession = await session();
  assert.ok(setSession && setSession !== initial, "Setting the initial password should rotate the session");
  assert.equal((await (await page.request.get(me)).json()).is_password_autoset, false);

  page = await browserContext.newPage();
  await page.goto(new URL("/settings/profile/security/", origin).href);
  await page.locator("#old_password").fill(first);
  await page.locator("#new_password").fill(next);
  await page.locator("#confirm_password").fill(next);
  const change = page.waitForResponse((r) => new URL(r.url()).pathname === "/auth/change-password/");
  await page.locator("form:has(#old_password) button[type=submit]").click();
  assert.equal((await change).status(), 200);
  const changed = await session();
  assert.ok(changed && changed !== setSession, "Changing the password should rotate the session");
  assert.equal((await page.request.get(me)).status(), 200);

  await page.goto(new URL("/settings/profile/general/", origin).href);
  await page.locator('button[aria-controls="change-email-dialog"]').click();
  const modal = page.getByRole("dialog");
  await modal.locator("input[name=email]").fill(nextEmail);
  await modal.locator("button[type=submit]").click();
  const code = modal.locator("input[name=code]");
  await code.waitFor();
  assert.equal(await code.evaluate((field) => field === document.activeElement), true);
  await code.fill(await emailedCode(page.request, inbox, nextEmail, 6));
  const verified = page.waitForResponse(
    (r) => new URL(r.url()).pathname === "/api/users/me/email/" && r.request().method() === "PATCH"
  );
  const logout = page.waitForResponse(
    (r) => new URL(r.url()).pathname === "/auth/sign-out/" && r.request().method() === "POST"
  );
  await modal.locator("button[type=submit]").click();
  assert.equal((await verified).status(), 200);
  assert.equal((await logout).status(), 302);
  assert.equal((await page.request.get(me)).status(), 401);

  await page.waitForURL((url) => url.pathname === "/");
  await page.locator("#member-email").fill(nextEmail);
  await page.locator("form:has(#member-email) button[type=submit]").click();
  await page.locator("#member-password").fill(next);
  await Promise.all([
    page.waitForResponse((r) => new URL(r.url()).pathname === "/auth/sign-in/" && r.status() === 302),
    page.locator("form:has(#member-password) button[type=submit]").click(),
  ]);
  assert.equal((await (await page.request.get(me)).json()).email, nextEmail);
});
