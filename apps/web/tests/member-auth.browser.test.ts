/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import assert from "node:assert/strict";
import { randomUUID } from "node:crypto";
import test from "node:test";
import { setTimeout } from "node:timers/promises";
import { chromium } from "playwright-core";

const web = process.env.PLANE_TEST_WEB_URL;
const space = process.env.PLANE_TEST_SPACE_URL;
const inbox = process.env.PLANE_TEST_MAILPIT_URL;

for (const [surface, url, prefix] of [
  ["Web", web, "/auth/"],
  ["Space", space, "/auth/spaces/"],
] as const) {
  test(surface + " signs in through the Svelte password form", async (context) => {
    const { PLANE_TEST_MEMBER_EMAIL: email, PLANE_TEST_MEMBER_PASSWORD: password } = process.env;
    assert.ok(url && email && password, "Set the disposable Web/Space URLs and member credentials");
    const browser = await chromium.launch({ channel: process.env.PLANE_TEST_BROWSER_CHANNEL });
    context.after(() => browser.close());
    const page = await browser.newPage();
    const pageErrors: string[] = [];
    page.on("pageerror", (error) => pageErrors.push(error.message));
    await page.goto(url);
    await page.locator("#member-email").fill(email);
    assert.deepEqual(pageErrors, [], "The sign-in page should hydrate without a client error");
    await page.locator("form:has(#member-email) button[type=submit]").click();
    await page.locator("#member-password").fill(password);
    const form = page.locator("form:has(#member-password)");
    assert.equal(new URL((await form.getAttribute("action")) ?? "", url).pathname, prefix + "sign-in/");
    await Promise.all([
      page.waitForResponse((r) => new URL(r.url()).pathname === prefix + "sign-in/" && r.status() === 302),
      form.locator("button[type=submit]").click(),
    ]);
    const me = await page.request.get(new URL("/api/users/me/", url).href);
    assert.equal(me.status(), 200);
    assert.equal((await me.json()).email, email);
  });

  test(surface + " creates a member through the Svelte emailed-code form", { skip: !inbox }, async (context) => {
    assert.ok(url && inbox);
    const browser = await chromium.launch({ channel: process.env.PLANE_TEST_BROWSER_CHANNEL });
    context.after(() => browser.close());
    const page = await browser.newPage();
    const email = "member-" + randomUUID() + "@example.test";
    await page.goto(url);
    await page.locator("#member-email").fill(email);
    await page.locator("form:has(#member-email) button[type=submit]").click();
    await page.locator("#member-code").waitFor();
    const search = new URL("/api/v1/search", inbox);
    search.searchParams.set("query", "to:" + email);
    let code = "";
    const deadline = Date.now() + 30000;
    // Poll the worker sequentially until Mailpit receives this recipient's message.
    /* eslint-disable no-await-in-loop */
    while (Date.now() < deadline && !code) {
      const result = await page.request.get(search.href);
      assert.equal(result.status(), 200);
      const data = (await result.json()) as { messages: { ID: string; To: { Address: string }[] }[] };
      const message = data.messages.find((item) => item.To.some((to) => to.Address === email));
      if (message) {
        const detail = await page.request.get(new URL("/api/v1/message/" + message.ID, inbox).href);
        const { Text } = (await detail.json()) as { Text: string };
        code = Text.match(/\b\d{8}\b/)?.[0] ?? "";
      }
      if (!code) await setTimeout(250);
    }
    /* eslint-enable no-await-in-loop */
    assert.ok(code, "Mailpit should receive the member's eight-digit code");
    await page.locator("#member-code").fill(code);
    await Promise.all([
      page.waitForResponse((r) => new URL(r.url()).pathname === prefix + "magic-sign-up/" && r.status() === 302),
      page.locator("form:has(#member-code) button[type=submit]").click(),
    ]);
    const me = await page.request.get(new URL("/api/users/me/", url).href);
    assert.equal(me.status(), 200);
    assert.equal((await me.json()).email, email);
  });
}
