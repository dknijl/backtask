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

async function resetLink(inbox: string, email: string) {
  const search = new URL("/api/v1/search", inbox);
  search.searchParams.set("query", "to:" + email);
  for (let attempt = 0; attempt < 50; attempt++) {
    const results = (await (await fetch(search)).json()) as { messages: { ID: string; Subject: string }[] };
    const mail = results.messages.find((item) => item.Subject.includes("new password"));
    if (mail) {
      const detail = (await (await fetch(new URL("/api/v1/message/" + mail.ID, inbox))).json()) as { Text: string };
      const url = detail.Text.match(/https?:\/\/[^\s<>]+/)?.[0];
      assert.ok(url, "Reset email must contain a link");
      return new URL(url);
    }
    await setTimeout(400);
  }
  throw new Error("No reset email reached Mailpit");
}

for (const surface of ["web", "space"]) {
  test(`${surface} serves and submits the Svelte form at the link delivered by its mail worker`, async (t) => {
    const origin = process.env.PLANE_TEST_ORIGIN;
    const inbox = process.env.PLANE_TEST_MAILPIT;
    assert.ok(origin && inbox, "Set PLANE_TEST_ORIGIN and PLANE_TEST_MAILPIT to a disposable installation");
    const app = surface === "space" ? "/spaces" : "";
    const auth = surface === "space" ? "/auth/spaces" : "/auth";
    const email = `recovery-${randomUUID()}@plane.example`;
    const freshPassword = "0!Aa" + randomUUID();
    const browser = await chromium.launch({ channel: process.env.PLANE_TEST_BROWSER_CHANNEL });
    t.after(() => browser.close());
    const owner = await browser.newContext();
    const newBrowser = await browser.newContext({ locale: "ja-JP" });
    const page = await newBrowser.newPage();
    const token = await owner.request.get(origin + "/auth/get-csrf-token/");
    const signup = await owner.request.post(origin + auth + "/sign-up/", {
      form: { email, password: "0!Aa" + randomUUID(), csrfmiddlewaretoken: (await token.json()).csrf_token },
      headers: { Referer: origin + "/" },
      maxRedirects: 0,
    });
    assert.equal(signup.status(), 302);
    assert.equal((await (await owner.request.get(origin + "/api/users/session/")).json()).user.email, email);

    await page.goto(origin + app + "/accounts/forgot-password/");
    const forgot = page.locator("form").filter({ has: page.locator("input[type=email]") });
    await forgot.locator("[name=email]").fill(email);
    await forgot.getByRole("button", { name: /.+/ }).click();
    await forgot.getByRole("status").waitFor();
    const link = await resetLink(inbox, email);
    assert.equal(link.origin, origin);
    assert.equal(link.pathname.replace(/\/$/, ""), app + "/accounts/reset-password");
    await page.goto(link.href);
    const reset = page.locator('form[action*="/reset-password/"]');
    await reset.locator("[name=password]").fill(freshPassword);
    await reset.locator("[name=confirm_password]").fill("mismatch");
    assert.equal(await reset.locator("[type=submit]").isDisabled(), true);
    await reset.locator("[name=confirm_password]").fill(freshPassword);
    const completed = page.waitForResponse(
      (response) =>
        response.request().method() === "POST" && new URL(response.url()).pathname.startsWith(auth + "/reset-password/")
    );
    await reset.locator("[type=submit]").click();
    const result = await completed;
    assert.equal(result.status(), 302);
    assert.ok(!result.headers().location?.includes("error_code"), "Replacement password must be accepted");
    const revoked = await owner.request.get(origin + "/api/users/session/");
    assert.equal(revoked.status(), 200);
    assert.deepEqual(await revoked.json(), { is_authenticated: false });
  });
}
