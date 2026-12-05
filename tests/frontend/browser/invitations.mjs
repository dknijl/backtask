/* eslint-disable no-await-in-loop -- The invitation UI must wait for the SMTP fixture to deliver its message. */
import assert from "node:assert/strict";
import { randomUUID } from "node:crypto";
import { setTimeout } from "node:timers/promises";

async function configureMail(admin, origin, smtpPort) {
  await admin.goto(origin + "/god-mode/email/");
  const smtp = admin.getByLabel("SMTP", { exact: true });
  await smtp.check();
  await admin.getByLabel("ホスト名", { exact: true }).fill("127.0.0.1");
  await admin.getByLabel("ポート番号").fill(smtpPort);
  await admin.getByLabel("送信元メールアドレス").fill("plane@example.test");
  await admin.getByLabel("セキュリティ").selectOption("");
  const save = admin.getByRole("button", { name: "変更を保存" });
  if (await save.isEnabled()) {
    await save.click();
    await admin.getByText("設定を保存しました").waitFor();
  }
  await admin.goto(origin + "/god-mode/authentication/");
  const magic = admin.getByRole("switch", { name: "ユニークコード", exact: true });
  if ((await magic.getAttribute("aria-checked")) === "true") {
    await magic.click();
    await admin.getByText("設定を保存しました").waitFor();
  }
}

async function invitationFromInbox(inbox, recipient, origin) {
  for (let attempt = 0; attempt < 90; attempt++) {
    const search = await fetch(inbox + "/api/v1/search?" + new URLSearchParams({ query: "to:" + recipient }));
    assert.ok(search.ok);
    const { messages } = await search.json();
    for (const message of messages) {
      const detail = await fetch(inbox + "/api/v1/message/" + encodeURIComponent(message.ID));
      const { Text } = await detail.json();
      const link = Text?.match(/https?:\/\/[^\s<>]*\/workspace-invitations\/\?[^\s<>]+/u)?.[0];
      if (link && new URL(link).origin === origin && new URL(link).hash.startsWith("#token=")) return link;
    }
    await setTimeout(1000);
  }
  throw new Error("Invitation did not reach the test SMTP inbox");
}

export async function checkInvitations({ browser, admin, member, origin, slug, inbox, smtpPort }) {
  await configureMail(admin, origin, smtpPort);
  const recipient = "native-guest-" + randomUUID().slice(0, 8) + "@example.test";
  const settings = origin + "/" + slug + "/settings/members/";
  await member.goto(settings);
  await member.locator("[data-member-add]").click();
  await member.locator("[name=invite_email]").fill(recipient);
  await member.locator("select[name=role]").selectOption("5");
  await member.locator("form:has(input[name=invite_email]) button[type=submit]").click();
  await member.getByText("成功", { exact: true }).waitFor();
  const link = await invitationFromInbox(inbox, recipient, origin);
  const guest = await browser.newContext();
  try {
    const page = await guest.newPage();
    await page.goto(link);
    await page.getByRole("button", { name: "ログイン" }).click();
    assert.ok(!page.url().includes("token="));
    await page.locator("[name=email]").fill(recipient);
    await page.locator("form button").click();
    const password = "Isolated-Browser-Fixture-209!";
    await page.locator("[name=password]").fill(password);
    await page.locator("input[autocomplete=new-password]").last().fill(password);
    await page.locator("button[type=submit]").click();
    await page.getByRole("button", { name: "承諾して参加" }).click();
    await page.waitForURL("**/" + slug + "/projects/");
    const newProject = page.getByRole("main").getByRole("button", {name:"プロジェクトを追加", exact:true});
    await page.getByRole("main").waitFor();
    assert.equal(await newProject.count(), 0);
    await member.reload();
    const row = member.locator(".member-row").filter({ hasText: recipient });
    const changed = member.waitForResponse((r) => r.request().method() === "PATCH" && r.url().includes("/members/"));
    await row.locator("select").selectOption("15");
    assert.ok((await changed).ok());
    await page.reload();
    await newProject.waitFor();
    await row.getByRole("button", { name: "削除", exact: true }).click();
    const removed = member.waitForResponse((r) => r.request().method() === "DELETE" && r.url().includes("/members/"));
    await row.getByRole("button", { name: "確認", exact: true }).click();
    assert.ok((await removed).ok());
    await row.waitFor({ state: "detached" });
    const denied = await guest.request.get(origin + "/api/workspaces/" + slug + "/projects/");
    assert.equal(denied.status(), 403);
    const revoked = await page.reload();
    assert.equal(revoked.status(), 404);
  } finally {
    await guest.close();
  }
}
