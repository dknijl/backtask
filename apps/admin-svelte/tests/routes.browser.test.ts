/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import assert from "node:assert/strict";
import test from "node:test";
import { chromium } from "playwright-core";

test("Svelte serves Japanese sign-in and all authenticated Admin deep links", async (context) => {
  const { PLANE_TEST_ADMIN_URL: url, PLANE_TEST_ADMIN_EMAIL: email, PLANE_TEST_ADMIN_PASSWORD: password } = process.env;
  assert.ok(url && email && password, "Set the Admin URL and administrator credentials for the disposable instance");
  const root = new URL(url.replace(/\/?$/, "/"));
  const browser = await chromium.launch({ channel: process.env.PLANE_TEST_BROWSER_CHANNEL });
  context.after(() => browser.close());
  const page = await browser.newPage({ locale: "en-US" });
  const assertSvelteInJapanese = async () => {
    assert.equal(await page.locator("html").getAttribute("lang"), "ja");
    assert.ok(
      await page.evaluate(() =>
        performance.getEntriesByType("resource").some(({ name }) => new URL(name).pathname.includes("/_admin-svelte/"))
      )
    );
  };

  const adminCsrf = () =>
    page.waitForResponse(
      (response) => response.ok() && new URL(response.url()).pathname === "/api/instances/admins/csrf/"
    );
  await Promise.all([adminCsrf(), page.goto(new URL("authentication/github/", root).href)]);
  const form = page.locator('form[action$="/api/instances/admins/sign-in/"]');
  await form.waitFor();
  await assertSvelteInJapanese();
  await form.locator("[name=email]").fill(email);
  await form.locator("[name=password]").fill(password);
  await form.getByRole("button", { name: "ログイン" }).click();
  await page.getByRole("heading", { name: "一般設定", exact: true }).waitFor();

  const routes = [
    ["general/", "一般設定"],
    ["email/", "メールアドレス"],
    ["workspace/", "ワークスペース"],
    ["workspace/create/", "ワークスペースを作成"],
    ["ai/", "AI"],
    ["image/", "Unsplash"],
    ["authentication/", "認証"],
    ...Object.entries({ google: "Google", github: "GitHub", gitlab: "GitLab", gitea: "Gitea" }).map(
      ([slug, provider]) => ["authentication/" + slug + "/", provider + " · 認証"]
    ),
  ];
  /* oxlint-disable no-await-in-loop -- each navigation reuses the same signed-in browser tab */
  for (const [path, heading] of routes) {
    await page.goto(new URL(path, root).href);
    await page.getByRole("heading", { name: heading, exact: true }).waitFor();
    await assertSvelteInJapanese();
  }
  /* oxlint-enable no-await-in-loop */
  await Promise.all([adminCsrf(), page.getByRole("button", { name: "サインアウト" }).click()]);
  await form.waitFor();
  await page.goto(new URL("workspace/", root).href);
  await form.waitFor();
  assert.equal(page.url(), root.href);
});
