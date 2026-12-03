import { openIssueForm } from "./issue-form.mjs";
import assert from "node:assert/strict";

export async function checkIssues(member, { slug, project }, origin) {
  const list = origin + "/" + slug + "/projects/" + project.id + "/issues/";
  await member.goto(list);
  const form = await openIssueForm(member);
  const draft = "Native work item " + Date.now();
  await form.locator("[name=name]").fill(draft);
  const created = member.waitForResponse((r) => r.request().method() === "POST" && r.url().endsWith("/issues/"));
  await form.locator("button[type=submit]").click();
  const response = await created;
  assert.equal(response.status(), 201);
  const item = await response.json();
  const label = project.identifier + "-" + item.sequence_id;
  await member.getByRole("link", { name: label + " · " + draft }).click();
  await member.waitForURL("**/browse/" + label + "/");
  await openIssueForm(member, true);
  const name = member.locator("[name=name]");
  await name.fill(draft + " revised");
  await member.locator("select[name=priority]").selectOption("high");
  const states = member.locator("select[name=state_id]");
  const next = await states
    .locator("option")
    .evaluateAll((options) => options.find((option) => !option.selected).value);
  await states.selectOption(next);
  const saved = member.waitForResponse((r) => r.request().method() === "PATCH" && r.url().includes(item.id));
  await member.getByRole("button", { name: "変更を保存" }).click();
  assert.equal((await saved).status(), 204);
  await member.reload();
  await openIssueForm(member, true);
  assert.equal(await name.inputValue(), draft + " revised");
  assert.equal(await states.inputValue(), next);
  assert.equal(await member.locator("select[name=priority]").inputValue(), "high");
  await member.getByRole("dialog").getByRole("button", { name: "閉じる", exact: true }).click();
  await member.locator(".issue-back").click();
  if (!(await member.getByRole("search").isVisible()))
    await member.getByRole("button", { name: "フィルター", exact: true }).click();
  await member.getByRole("search").locator("input[type=search]").fill(draft);
  await member.getByRole("search").getByRole("button").click();
  await member.getByRole("link", { name: label + " · " + draft + " revised" }).waitFor();
  return item;
}
