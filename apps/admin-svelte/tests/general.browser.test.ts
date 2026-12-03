/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import assert from "node:assert/strict";
import { randomUUID } from "node:crypto";
import { after, before, test } from "node:test";
import { chromium } from "playwright-core";
import type { Browser, Page, Request } from "playwright-core";

function required(name: string) {
  const value = process.env[name];
  assert.ok(value, `Set ${name} for the disposable Plane instance`);
  return value;
}

const adminUrl = new URL(required("PLANE_TEST_ADMIN_URL").replace(/\/?$/, "/"));
const generalUrl = new URL("general", adminUrl);
const apiUrl = new URL("/api/instances/", adminUrl);
const adminEmail = required("PLANE_TEST_ADMIN_EMAIL");
const adminPassword = required("PLANE_TEST_ADMIN_PASSWORD");
const memberEmail = required("PLANE_TEST_MEMBER_EMAIL");
const memberPassword = required("PLANE_TEST_MEMBER_PASSWORD");
const english = process.env.PLANE_TEST_LANGUAGE === "en";
const labels = english
  ? {
      save: "Save changes",
      name: "Name of instance",
      share: "Let Plane collect anonymous usage data",
      email: "Email",
      id: "Instance ID",
      saved: "Settings updated successfully",
    }
  : {
      save: "変更を保存",
      name: "インスタンス名",
      share: "匿名の利用状況データを Plane に送信する",
      email: "メールアドレス",
      id: "インスタンス ID",
      saved: "設定を保存しました",
    };

let browser: Browser;

before(async () => {
  browser = await chromium.launch({ channel: process.env.PLANE_TEST_BROWSER_CHANNEL });
});
after(async () => browser?.close());

async function newPage() {
  const page = await browser.newPage({ locale: english ? "en-US" : "ja-JP" });
  if (english) await page.addInitScript(() => localStorage.setItem("userLanguage", "en"));
  return page;
}

async function visitSignIn(page: Page) {
  await page.goto(generalUrl.href);
  await page.waitForURL(adminUrl.href);
  const form = page.locator('form[action$="/api/instances/admins/sign-in/"]');
  await form.locator('input[type="password"]').waitFor();
  assert.equal(await page.getByRole("button", { name: labels.save }).count(), 0);
  return form;
}

function isSettingsWrite(request: Request) {
  return request.method() === "PATCH" && request.url() === apiUrl.href;
}

test("a signed-in workspace user reaches admin sign-in on a direct visit", async (t) => {
  const page = await newPage();
  t.after(() => page.close());
  const csrf = await page.request.get(new URL("/auth/get-csrf-token/", adminUrl).href);
  assert.equal(csrf.status(), 200);
  const login = await page.request.post(new URL("/auth/sign-in/", adminUrl).href, {
    form: { email: memberEmail, password: memberPassword, csrfmiddlewaretoken: (await csrf.json()).csrf_token },
    headers: { Referer: adminUrl.href },
    maxRedirects: 0,
  });
  assert.equal(login.status(), 302);
  const me = await page.request.get(new URL("/api/users/me/", adminUrl).href);
  assert.equal(me.status(), 200);
  assert.equal((await me.json()).email, memberEmail);
  await visitSignIn(page);
});

test("an instance admin can retry a rejected save and read the instance name after reload", async (t) => {
  const page = await newPage();
  t.after(() => page.close());
  const form = await visitSignIn(page);
  await form.locator('input[type="email"]').fill(adminEmail);
  await form.locator('input[type="password"]').fill(adminPassword);
  await form.locator('button[type="submit"]').click();

  const name = page.getByRole("textbox", { name: labels.name });
  const telemetry = page.getByRole("switch", { name: labels.share });
  const save = page.getByRole("button", { name: labels.save });
  await name.waitFor();
  assert.equal(await page.locator("html").getAttribute("lang"), english ? "en" : "ja");
  assert.equal(page.url().replace(/\/$/, ""), generalUrl.href);
  const info = await page.request.get(apiUrl.href);
  assert.equal(info.status(), 200);
  const { instance } = await info.json();
  const admins = await page.request.get(new URL("admins/", apiUrl).href);
  assert.equal(admins.status(), 200);
  const adminList: { user_detail: { email: string } }[] = await admins.json();
  const [firstAdmin] = adminList;
  assert.ok(firstAdmin, "instance must have an admin");
  assert.ok(
    adminList.every((admin) => admin.user_detail.email !== memberEmail),
    "member fixture must be a non-admin"
  );
  const email = page.getByRole("textbox", { name: labels.email, exact: true });
  const id = page.getByRole("textbox", { name: labels.id });
  assert.equal(await email.inputValue(), firstAdmin.user_detail.email);
  assert.equal(await id.inputValue(), instance.instance_id);
  assert.equal(await email.isEditable(), false);
  assert.equal(await id.isEditable(), false);
  const original = { instance_name: instance.instance_name };
  assert.equal(await name.inputValue(), original.instance_name);
  assert.equal(await telemetry.count(), 0);
  assert.equal(instance.is_telemetry_enabled, false);
  assert.equal(await save.isDisabled(), true);

  const draft = { instance_name: `Plane ${randomUUID()}` };
  const writes: unknown[] = [];
  page.on("request", (request) => {
    if (isSettingsWrite(request)) writes.push(request.postDataJSON());
  });
  await name.fill(draft.instance_name);
  await page.route(apiUrl.href, (route) =>
    isSettingsWrite(route.request())
      ? route.fulfill({ status: 503, json: { error: "Temporarily unavailable" } })
      : route.continue()
  );
  const submit = async () => {
    const [response] = await Promise.all([page.waitForResponse((res) => isSettingsWrite(res.request())), save.click()]);
    return response.status();
  };
  assert.equal(await submit(), 503);
  await save.and(page.locator(":enabled")).waitFor();
  assert.equal(await name.inputValue(), draft.instance_name);
  assert.deepEqual(writes, [draft]);
  await page.unroute(apiUrl.href);

  try {
    assert.equal(await submit(), 200);
    await page.getByText(labels.saved, { exact: true }).waitFor();
    await save.and(page.locator(":disabled")).waitFor();
    await page.reload();
    await name.waitFor();
    assert.equal(await name.inputValue(), draft.instance_name);
    assert.equal(await save.isDisabled(), true);
    assert.deepEqual(writes, [draft, draft]);
  } finally {
    const restored = await page.request.patch(apiUrl.href, { data: original });
    assert.equal(restored.status(), 200, "restore original settings");
  }
});
