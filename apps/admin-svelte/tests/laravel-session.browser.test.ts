/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import assert from "node:assert/strict";
import test from "node:test";
import { chromium, type APIRequestContext } from "playwright-core";

async function submitMemberForm(request: APIRequestContext, url: URL, fields: Record<string, string> = {}) {
  const csrf = await request.get(new URL("/auth/get-csrf-token/", url).href);
  assert.equal(csrf.status(), 200);
  const response = await request.post(url.href, {
    form: { ...fields, csrfmiddlewaretoken: (await csrf.json()).csrf_token },
    headers: { Referer: url.href },
    maxRedirects: 0,
  });
  assert.equal(response.status(), 302);
}

test("Laravel Admin sign-out revokes the session on the settings API and preserves the workspace session", async (t) => {
  const {
    PLANE_TEST_ADMIN_URL: url,
    PLANE_TEST_ADMIN_EMAIL: email,
    PLANE_TEST_ADMIN_PASSWORD: password,
    PLANE_TEST_MEMBER_EMAIL: memberEmail,
    PLANE_TEST_MEMBER_PASSWORD: memberPassword,
  } = process.env;
  assert.ok(url && email && password && memberEmail && memberPassword, "Set the disposable Admin and member fixtures");
  const root = new URL(url.replace(/\/?$/, "/"));
  const endpoint = (path: string) => new URL(path, root).href;
  const browser = await chromium.launch({ channel: process.env.PLANE_TEST_BROWSER_CHANNEL });
  t.after(() => browser.close());
  const context = await browser.newContext({ locale: "ja-JP" });
  const page = await context.newPage();

  await submitMemberForm(context.request, new URL("/auth/sign-in/", root), {
    email: memberEmail,
    password: memberPassword,
  });
  const member = async () => {
    const me = await context.request.get(endpoint("/api/users/me/"));
    assert.equal(me.status(), 200);
    assert.equal((await me.json()).email, memberEmail);
  };
  await member();
  await page.goto(new URL("general/", root).href);
  const form = page.locator('form[action$="/admins/sign-in/"]');
  await form.locator("[name=email]").fill(email);
  await form.locator("[name=password]").fill(password);
  await form.getByRole("button", { name: "ログイン" }).click();
  await page.getByRole("heading", { name: "一般設定", exact: true }).waitFor();
  const adminMe = endpoint("/api/instances/admins/me/");
  assert.equal((await (await context.request.get(adminMe)).json()).email, email);

  // Save a second copy of the signed-in browser state to check server-side revocation after logout.
  const signedIn = await context.storageState();
  assert.ok(signedIn.cookies.some((cookie) => cookie.name === "plane_admin_session" && cookie.httpOnly));
  assert.ok(!signedIn.cookies.some((cookie) => cookie.name === "admin-session-id"));
  const beforeLogout = await browser.newContext({ storageState: signedIn });
  assert.equal((await beforeLogout.request.get(adminMe)).status(), 200);
  await page.getByRole("button", { name: "サインアウト" }).click();
  await form.waitFor();
  assert.ok([401, 403].includes((await beforeLogout.request.get(adminMe)).status()));
  await member();
});

for (const prefix of ["/auth/", "/auth/spaces/"]) {
  test(`Laravel issues and revokes a member session through ${prefix}`, async (t) => {
    const {
      PLANE_TEST_ADMIN_URL: origin,
      PLANE_TEST_MEMBER_EMAIL: email,
      PLANE_TEST_MEMBER_PASSWORD: password,
    } = process.env;
    assert.ok(origin && email && password, "Set the disposable member fixture and Admin URL");
    const base = new URL(prefix, origin);
    const browser = await chromium.launch({ channel: process.env.PLANE_TEST_BROWSER_CHANNEL });
    t.after(() => browser.close());
    const context = await browser.newContext();
    await submitMemberForm(context.request, new URL("sign-in/", base), { email, password });

    const state = await context.storageState();
    assert.ok(state.cookies.some((cookie) => cookie.name === "plane_user_session" && cookie.httpOnly));
    assert.ok(!state.cookies.some((cookie) => cookie.name === "session-id"));
    const signedIn = await browser.newContext({ storageState: state });
    const me = new URL("/api/users/me/", base).href;
    const response = await signedIn.request.get(me);
    assert.equal(response.status(), 200);
    assert.equal((await response.json()).email, email);

    await submitMemberForm(context.request, new URL("sign-out/", base));
    assert.ok([401, 403].includes((await signedIn.request.get(me)).status()));
  });
}
