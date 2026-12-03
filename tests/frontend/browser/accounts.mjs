/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import assert from "node:assert/strict";
import { randomUUID } from "node:crypto";
import { usePlaneDashboard } from "./workspaces.mjs";

export async function checkAccountScreens(browser, origin, screenshot = async () => {}) {
  const context = await browser.newContext({ locale: "ja-JP" });
  const page = await context.newPage();
  const id = randomUUID().slice(0, 8),
    email = "profile-" + id + "@example.test";
  const name = "プロファイル検証",
    slug = "onboard-" + id;
  try {
    await page.goto(origin + "/sign-up/");
    await page.locator("input[name=email]").fill(email);
    await page.locator("form button").click();
    await page.locator("input[name=password]").fill("Disposable-Checkout-Profile-992!");
    await page.locator("input[autocomplete=new-password]").last().fill("Disposable-Checkout-Profile-992!");
    await page.locator("button[type=submit]").click();
    await page.waitForURL((url) => /^\/onboarding\/?$/.test(url.pathname));
    await page.locator("input[name=first_name]").waitFor();
    await screenshot(page, "onboarding-profile");
    await page.locator("input[name=first_name]").fill(name);
    await page.getByRole("button", { name: "Continue", exact: true }).click();
    await page.locator("input[name=slug]").waitFor();
    await page.reload();
    await page.locator("input[name=slug]").waitFor();
    await page.getByRole("button", { name: "戻る", exact: true }).click();
    assert.equal(await page.locator("input[name=first_name]").inputValue(), name);
    await page.getByRole("button", { name: "Continue", exact: true }).click();
    await page.locator("input[name=slug]").waitFor();
    await screenshot(page, "onboarding-workspace");
    await page.locator("input[name=name]").fill("Portfolio " + id);
    await page.locator("input[name=slug]").fill(slug);
    await page.locator("select[name=organization_size]").selectOption("2-10");
    await page.getByRole("button", { name: "Continue", exact: true }).click();
    await page.getByRole("heading", { name: "Invite your teammates" }).waitFor();
    await screenshot(page, "onboarding-invite");
    await page.getByRole("button", { name: "I’ll do it later" }).click();
    await page.waitForURL((url) => url.pathname.replace(/\/$/, "") === "/" + slug);
    await usePlaneDashboard(page, slug);
    assert.equal((await (await context.request.get(origin + "/api/users/me/profile/")).json()).is_onboarded, true);
    await page.getByRole("button", { name: "Take a Product Tour" }).click();
    await page.getByRole("heading", { name: "Plan with work items" }).waitFor();
    await page.getByRole("button", { name: "Next", exact: true }).click();
    await page.getByRole("heading", { name: "Move with cycles" }).waitFor();
    await page.locator("dialog.tour[open] .tour-close").click();
    await page.locator("dialog.tour[open]").waitFor({ state: "hidden" });
    assert.equal((await (await context.request.get(origin + "/api/users/me/profile/")).json()).is_tour_completed, true);

    await page.goto(origin + "/settings/profile/general/");
    assert.equal(await page.locator("input[name=email]").inputValue(), email);
    await page.getByRole("button", { name: "Upload profile image" }).click();
    const bytes = Buffer.from(
      "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a3E8AAAAASUVORK5CYII=",
      "base64"
    );
    await page
      .locator("dialog[open] input[type=file]")
      .setInputFiles({ name: "avatar.png", mimeType: "image/png", buffer: bytes });
    await page.locator("dialog[open] form button").first().click();
    await page.locator(".profile-cover .avatar img").waitFor();
    const asset = await page.locator(".avatar img").getAttribute("src");
    assert.deepEqual(await (await context.request.get(new URL(asset, origin).href)).body(), bytes);
    await page.locator(".change-cover").click();
    const chooser = page.locator("dialog[open] .cover-gallery");
    assert.equal(await chooser.getByRole("button", { name: "Unsplash" }).count(), 0);
    const cover = chooser.getByRole("button", { name: "Select cover image 29", exact: true });
    await cover.click();
    await page.locator(".profile-cover img.cover").waitFor();
    const photo = "/static/cover-images/image_29.jpg";
    assert.equal(await page.locator(".profile-cover img.cover").getAttribute("src"), photo);
    assert.equal((await (await context.request.get(origin + photo)).body()).readUInt16BE(0), 0xffd8);
    await page.reload();
    await page.locator(".profile-cover img.cover").waitFor();
    assert.equal(await page.locator(".profile-cover img.cover").getAttribute("src"), photo);
    await screenshot(page, "profile-general");
    await page.goto(origin + "/settings/profile/preferences/");
    await page.locator("#first-day").waitFor();
    await page.locator("#first-day").selectOption("2");
    await page.locator("[role=status]").filter({ hasText: /./u }).waitFor();
    await page.reload();
    assert.equal(await page.locator("#first-day").inputValue(), "2");
    await screenshot(page, "profile-preferences");
    const theme = page.locator("#theme");
    assert.equal(await theme.locator("option").count(), 6);
    await theme.selectOption("dark-contrast");
    await page.waitForFunction(() => document.documentElement.dataset.theme === "dark-contrast");
    await theme.selectOption("custom");
    const form = page.locator(".custom-theme");
    const palette = { primary: "#a336e0", background: "#234589", darkPalette: true };
    const imported = page.waitForResponse(
      (r) => r.request().method() === "PATCH" && r.url().endsWith("/api/users/me/profile/")
    );
    await form
      .locator('input[type="file"]')
      .setInputFiles({
        name: "theme.json",
        mimeType: "application/json",
        buffer: Buffer.from(JSON.stringify(palette)),
      });
    assert.equal((await imported).status(), 200);
    await page.waitForFunction(() => document.documentElement.style.colorScheme === "dark");
    const downloaded = page.waitForEvent("download");
    await form.getByRole("button", { name: "Download config" }).click();
    const stream = await (await downloaded).createReadStream();
    const chunks = [];
    for await (const chunk of stream) chunks.push(chunk);
    assert.equal(JSON.parse(Buffer.concat(chunks).toString()).primary, palette.primary);
    await page.evaluate(() => localStorage.removeItem("plane-custom-palette"));
    await page.reload();
    await page.waitForFunction(() => document.documentElement.style.colorScheme === "dark");
    assert.equal(await form.locator("input[name=primary]").inputValue(), palette.primary);
    const secondary = await browser.newContext({ locale: "ja-JP" });
    try {
      await secondary.addCookies(await context.cookies());
      const independent = await secondary.newPage();
      await independent.goto(origin + "/settings/profile/preferences/");
      await independent.waitForFunction(
        () =>
          document.documentElement.dataset.theme === "custom" && document.documentElement.style.colorScheme === "dark"
      );
      assert.equal(await independent.locator("input[name=background]").inputValue(), palette.background);
    } finally {
      await secondary.close();
    }
    await theme.selectOption("system");
    await page.waitForFunction(() => document.documentElement.dataset.theme !== "custom");
    await page.goto(origin + "/settings/profile/notifications/");
    const toggle = page.locator("button[role=switch]").first();
    const before = await toggle.getAttribute("aria-checked");
    await toggle.click();
    await page.waitForFunction(
      (expected) => document.querySelector("button[role=switch]")?.getAttribute("aria-checked") === expected,
      String(before !== "true")
    );
    await page.reload();
    assert.equal(await toggle.getAttribute("aria-checked"), String(before !== "true"));
    await screenshot(page, "profile-notifications");
    await page.goto(origin + "/settings/profile/security/");
    await page.locator("input[name=old_password]").waitFor();
    await screenshot(page, "profile-security");
    await page.goto(origin + "/settings/profile/general/");
    await page.locator(".settings-control button.danger").click();
    await page.locator("dialog[open] button.danger").click();
    await page.waitForURL(origin + "/");
    assert.equal((await (await context.request.get(origin + "/api/users/session/")).json()).is_authenticated, false);
  } finally {
    await context.close();
  }
}
