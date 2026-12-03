import { openIssueForm } from "./issue-form.mjs";
import assert from "node:assert/strict";

export async function checkArchive(member, { slug, project }, origin) {
  const list = origin + "/" + slug + "/projects/" + project.id + "/issues/";
  const path = origin + "/api/workspaces/" + slug + "/projects/" + project.id + "/issues/";
  await member.goto(list);
  const name = "完了して保管する課題";
  const form = await openIssueForm(member);
  await form.locator("[name=name]").fill(name);
  await form.locator("select[name=state_id]").selectOption({ label: "完了" });
  await form.locator("button[type=submit]").click();
  await member.getByRole("link").filter({ hasText: name }).click();
  const archived = member.waitForResponse((r) => r.request().method() === "POST" && r.url().endsWith("/archive/"));
  await member.getByRole("button", { name: "アーカイブ", exact: true }).click();
  assert.equal((await archived).status(), 200);
  await member.waitForURL("**/archives/issues/*/");
  const id = new URL(member.url()).pathname.split("/").findLast(Boolean);
  const archivedDetail = await member.request.get(path + id + "/");
  assert.equal(archivedDetail.status(), 200);
  assert.ok((await archivedDetail.json()).archived_at);
  await member.getByRole("button", { name: "復元", exact: true }).click();
  await member.waitForURL(/\/browse\/[^/]+\/?$/u);
  assert.equal((await member.request.get(path + id + "/")).status(), 200);
  await member.getByRole("button", { name: "削除", exact: true }).click();
  const removed = member.waitForResponse((r) => r.request().method() === "DELETE" && r.url().includes(id));
  await member.getByRole("button", { name: "確認", exact: true }).click();
  assert.equal((await removed).status(), 204);
  await member.waitForURL("**/projects/*/issues/");
  assert.equal((await member.request.get(path + id + "/")).status(), 404);
}
