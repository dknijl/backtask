/* eslint-disable no-await-in-loop -- The recovery flow polls for each committed SMTP delivery. */
import assert from "node:assert/strict";
import { randomUUID } from "node:crypto";
import { setTimeout } from "node:timers/promises";

async function deliveredText(inbox, recipient, match) {
  for (let attempt = 0; attempt < 60; attempt++) {
    const response = await fetch(inbox + "/api/v1/search?" + new URLSearchParams({ query: "to:" + recipient }));
    assert.ok(response.ok);
    for (const message of (await response.json()).messages) {
      const detail = await fetch(inbox + "/api/v1/message/" + encodeURIComponent(message.ID));
      const found = (await detail.json()).Text?.match(match);
      if (found) return found[0];
    }
    await setTimeout(1000);
  }
  throw new Error("Expected mail did not reach the fixture inbox");
}

export async function checkRecovery(browser, admin, origin, inbox) {
  const user = await browser.newContext();
  try {
    const page = await user.newPage();
    const recipient = "recovery-" + randomUUID().slice(0, 8) + "@example.test";
    await admin.goto(origin + "/god-mode/authentication/");
    const magic = admin.getByRole("switch", { name: "ユニークコード", exact: true });
    if ((await magic.getAttribute("aria-checked")) === "false") {
      await magic.click();
      await admin.getByText("設定を保存しました").waitFor();
    }
    await page.goto(origin + "/spaces/");
    await page.locator("[name=email]").fill(recipient);
    await page.locator("form button").click();
    const correctCode = await deliveredText(inbox, recipient, /\b\d{8}\b/u);
    const wrongCode = correctCode === "00000000" ? "11111111" : "00000000";
    await page.locator("[name=code]").fill(wrongCode);
    await page.locator("button[type=submit]").click();
    await page.getByRole("alert").waitFor();
    assert.equal(await page.locator("[name=code]").inputValue(), wrongCode);
    await page.locator("[name=code]").fill(correctCode);
    await page.locator("button[type=submit]").click();
    await page.locator(".space-account summary").waitFor();
    assert.equal(await page.locator(".space-account summary").getAttribute("aria-label"), recipient);
    await page.locator(".space-account summary").click();
    await page.getByRole("button", { name: "Sign out" }).click();
    await page.locator("[name=email]").waitFor();
    await page.goto(origin + "/spaces/accounts/forgot-password/");
    await page.locator("[name=email]").fill(recipient);
    await page.locator("form button").click();
    await page.getByRole("status").waitFor();
    const reset = await deliveredText(inbox, recipient, /https?:\/\/[^\s<>]*\/accounts\/reset-password\/?\?[^\s<>]+/u);
    assert.equal(new URL(reset).origin, origin);
    assert.match(new URL(reset).pathname, /^\/spaces\//u);
    await page.goto(reset);
    await page.locator("[name=password]").fill("aaaaaaaa");
    await page.locator("input[autocomplete=new-password]").last().fill("aaaaaaaa");
    await page.locator("button[type=submit]").click();
    await page.getByRole("alert").filter({hasText:"強力なパスワード"}).waitFor();
    assert.equal(page.url(), reset);
    assert.equal(await page.locator("[name=password]").inputValue(), "aaaaaaaa");
    assert.equal(await page.locator("input[autocomplete=new-password]").last().inputValue(), "aaaaaaaa");
    const password = "Changed-Disposable-Passphrase-82!";
    await page.locator("[name=password]").fill(password);
    await page.locator("input[autocomplete=new-password]").last().fill(password);
    await page.locator("button[type=submit]").click();
    await page.locator("[name=email]").fill(recipient);
    await page.locator("form button").click();
    await page.locator("[name=password]").fill(password);
    await page.locator("button[type=submit]").click();
    await page.locator(".space-account summary").waitFor();
    assert.equal(await page.locator(".space-account summary").getAttribute("aria-label"), recipient);
  } finally {
    await user.close();
  }
}
