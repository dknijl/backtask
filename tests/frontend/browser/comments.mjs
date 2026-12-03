import { openIssueForm } from "./issue-form.mjs";
import assert from "node:assert/strict";

const commentForm = (tab) => tab.locator("form:has([name=comment])");

export async function checkReceivedNotification(inbox, workspace, issueName) {
  const inboxPath = new URL(workspace).pathname;
  const list = await inbox.request.get(
    new URL(workspace).origin +
      "/api/workspaces" +
      inboxPath +
      "/users/notifications/?per_page=30&cursor=30:0:0",
  );
  assert.equal(list.status(), 200);
  const notices = (await list.json()).results;
  assert.ok(
    notices.some((n) => n.data?.issue?.name === issueName),
    "The recipient must receive an assignment notification for their work item.",
  );
  await inbox.goto(workspace + "/notifications/");
  const notice = inbox
    .locator(".notice")
    .filter({ hasText: issueName })
    .first();
  await notice.click();
  await inbox.locator(".notice-details a").waitFor();
  await inbox.getByRole("button", { name: "アーカイブ", exact: true }).click();
  await inbox.locator(".notice-details").waitFor({ state: "detached" });
  await inbox.getByLabel("受信トレイフィルター").selectOption("archived");
  await notice.click();
  await inbox
    .getByRole("button", { name: "アーカイブ解除", exact: true })
    .click();
  await inbox.locator(".notice-details").waitFor({ state: "detached" });
  await inbox.reload();
  await notice.waitFor();
  await inbox.locator(".inbox-type summary").click();
  await inbox.getByRole("checkbox", { name: "自分が作成" }).check();
  await inbox.locator(".inbox-type summary").click();
  await notice.click();
  await inbox.locator(".notice-details select").selectOption("3");
  await inbox.getByRole("button", { name: "スヌーズ", exact: true }).click();
  await inbox.locator(".notice-details").waitFor({ state: "detached" });
  await inbox.getByLabel("受信トレイフィルター").selectOption("snoozed");
  await notice.click();
  await inbox
    .getByRole("button", { name: "スヌーズ解除", exact: true })
    .click();
  await inbox.locator(".notice-details").waitFor({ state: "detached" });
  await inbox.reload();
  await notice.waitFor();
}

export async function checkIssueTeam(owner, teammate, issueLink, memberId) {
  const destination = new URL(
    await issueLink.getAttribute("href"),
    teammate.url(),
  ).href;
  await issueLink.click();
  await teammate.waitForURL(destination);
  const detail = teammate.url();
  const manager = await owner.context().newPage();
  try {
    await manager.goto(detail);
    await openIssueForm(manager, true);
    const form = manager.locator("form:has([name=assignee_ids])");
    await form.locator("[name=assignee_ids]").selectOption(memberId);
    const saved = manager.waitForResponse(
      (r) => r.request().method() === "PATCH" && r.url().includes("/issues/"),
    );
    await form.locator("button[type=submit]").click();
    assert.equal((await saved).status(), 204);
    const inbox = await teammate.context().newPage();
    try {
      const workspace = detail.split("/").slice(0, 4).join("/");
      await checkReceivedNotification(
        inbox,
        workspace,
        "第二のメンバーが作成した課題",
      );
    } finally {
      await inbox.close();
    }
    await teammate.reload();
    await openIssueForm(teammate, true);
    const selection = teammate.locator("[name=assignee_ids]");
    await selection.waitFor();
    assert.deepEqual(
      await selection
        .locator("option:checked")
        .evaluateAll((options) => options.map((row) => row.value)),
      [memberId],
    );

    await teammate
      .getByRole("dialog")
      .getByRole("button", { name: "閉じる", exact: true })
      .click();
    const instruction = "管理者からの確認事項";
    await commentForm(manager).locator("[contenteditable=true]").fill(instruction);
    const published = manager.waitForResponse(
      (r) => r.request().method() === "POST" && r.url().endsWith("/comments/"),
    );
    await commentForm(manager).locator("button[type=submit]").click();
    const comments = (await published).url();
    await manager.locator("article").filter({ hasText: instruction }).waitFor();
    await teammate.reload();
    const instructionCard = teammate
      .locator("article")
      .filter({ hasText: instruction });
    await instructionCard.waitFor();
    assert.equal(await instructionCard.getByRole("button", {name:/^(編集|削除)$/u}).count(), 0);
    await instructionCard.locator(".reaction-add").waitFor();

    const message = "確認しました <設計> & テスト";
    await commentForm(teammate).locator("[contenteditable=true]").fill(message);
    await commentForm(teammate).locator("button[type=submit]").click();
    const reply = teammate.locator("article").filter({ hasText: message });
    await reply.getByRole("button", { name: "編集", exact: true }).click();
    const revised = message + " 完了";
    const editing = teammate.locator("form:has([name=edit_comment])");
    await editing.locator("[contenteditable=true]").fill(revised);
    await editing
      .getByRole("button", { name: "変更を保存", exact: true })
      .click();
    await teammate.locator("article").filter({ hasText: revised }).waitFor();
    await manager.reload();
    await manager.locator("article").filter({ hasText: revised }).waitFor();
    const remove = manager.locator("article").filter({ hasText: instruction });
    await remove.getByRole("button", { name: "削除", exact: true }).click();
    await remove.getByRole("button", { name: "確認", exact: true }).click();
    await remove.waitFor({ state: "detached" });
    await manager.reload();
    await manager.locator("article").filter({ hasText: revised }).waitFor();
    assert.equal(
      await manager.locator("article").filter({ hasText: instruction }).count(),
      0,
    );
    const rows = await (await manager.request.get(comments)).json();
    assert.deepEqual(
      rows.map((row) => row.comment_stripped.trim()),
      [revised],
    );
    return { detail, comments };
  } finally {
    await manager.close();
  }
}
