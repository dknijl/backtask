import { openIssueForm } from "./issue-form.mjs";
import assert from "node:assert/strict";

async function submitForm(page, method, form, status) {
  const result = page.waitForResponse(
    (response) => response.request().method() === method && /\/api\/(?!.*csrf)/u.test(response.url())
  );
  await form.locator('button:not([type]),button[type="submit"]').first().click();
  const response = await result;
  assert.equal(response.status(), status);
  return response;
}

async function createEntry(page, values, expected) {
  await page.locator("[data-create-entry]").first().click();
  const fields = page.locator("[data-taxonomy-form]");
  await fields.locator("[name=name]").fill(values.name);
  await fields.locator("[name=color]").fill(values.color);
  await fields.locator("[name=description]").fill(values.description);
  if (values.group) await fields.locator("[name=group]").selectOption(values.group);
  const response = await submitForm(page, "POST", fields, expected);
  const { id } = await response.json();
  await page.locator('[data-entry="' + id + '"] strong').waitFor();
  return id;
}

async function removeEntry(page, row, expected) {
  await row.getByRole("button", { name: "削除", exact: true }).click();
  const changed = page.waitForResponse((r) => r.request().method() === "DELETE");
  await row.getByRole("button", { name: "確認", exact: true }).click();
  assert.equal((await changed).status(), expected);
}

export async function checkCatalog(owner, { slug, project }, issue, origin) {
  const projects = origin + "/" + slug + "/projects/";
  const settings = origin + "/" + slug + "/settings/projects/" + project.id + "/";
  const detail = origin + "/" + slug + "/browse/" + project.identifier + "-" + issue.sequence_id + "/";
  await owner.goto(projects);
  await owner
    .getByRole("main")
    .locator('a.card-settings[href$="/' + project.id + '/"]')
    .click();
  await owner.locator('aside a[href$="/' + project.id + '/states/"]').click();
  const original = await owner.locator("li[data-entry]:has([name=default_state]:checked)").getAttribute("data-entry");
  const newState = await createEntry(
    owner,
    { name: "確認中", description: "担当者が確認しています", color: "#a05bc3", group: "started" },
    200
  );
  const stateRow = owner.locator('[data-entry="' + newState + '"]');
  await stateRow.getByRole("button", { name: "編集", exact: true }).click();
  const stateForm = owner.locator("[data-taxonomy-form]");
  await stateForm.locator("[name=name]").fill("レビュー待ち");
  await submitForm(owner, "PATCH", stateForm, 200);
  const marked = owner.waitForResponse((r) => r.request().method() === "POST" && r.url().endsWith("/mark-default/"));
  await stateRow.locator("[name=default_state]").check();
  assert.equal((await marked).status(), 204);
  await owner.reload();
  await stateRow.getByText("レビュー待ち", { exact: true }).waitFor();
  assert.equal(await stateRow.locator("[name=default_state]").isChecked(), true);
  await owner.locator('aside a[href$="/' + project.id + '/labels/"]').click();
  await owner.waitForURL(settings + "labels/");
  await owner.locator(".catalog-settings .catalog-toolbar").waitFor();
  const newLabel = await createEntry(owner, { name: "デザイン", color: "#4477bb", description: "レビュー依頼" }, 201);
  const labelRow = owner.locator('[data-entry="' + newLabel + '"]');
  await labelRow.getByRole("button", { name: "編集", exact: true }).click();
  const labelForm = owner.locator("[data-taxonomy-form]");
  await labelForm.locator("[name=name]").fill("要デザイン確認");
  await submitForm(owner, "PATCH", labelForm, 200);
  await owner.goto(detail);
  await openIssueForm(owner, true);
  const issueForm = owner.locator("form:has([name=state_id])");
  const originalState = await issueForm.locator("[name=state_id]").inputValue();
  await issueForm.locator("[name=state_id]").selectOption(newState);
  await issueForm.getByLabel("要デザイン確認", { exact: true }).check();
  await submitForm(owner, "PATCH", issueForm, 204);
  await owner.reload();
  await openIssueForm(owner, true);
  assert.equal(await issueForm.locator("[name=state_id]").inputValue(), newState);
  assert.equal(await issueForm.getByLabel("要デザイン確認", { exact: true }).isChecked(), true);
  await owner.goto(settings + "states/");
  const originalRow = owner.locator('[data-entry="' + original + '"]');
  const restored = owner.waitForResponse((r) => r.request().method() === "POST" && r.url().endsWith("/mark-default/"));
  await originalRow.locator("[name=default_state]").check();
  assert.equal((await restored).status(), 204);
  await removeEntry(owner, stateRow, 400);
  await owner.getByRole("alert").waitFor();
  await owner.goto(detail);
  await openIssueForm(owner, true);
  await issueForm.locator("[name=state_id]").selectOption(originalState);
  await issueForm.getByLabel("要デザイン確認", { exact: true }).uncheck();
  await submitForm(owner, "PATCH", issueForm, 204);
  await owner.reload();
  await openIssueForm(owner, true);
  assert.equal(await issueForm.getByLabel("要デザイン確認", { exact: true }).isChecked(), false);
  await owner.goto(settings + "states/");
  await removeEntry(owner, stateRow, 204);
  await owner.goto(settings + "labels/");
  await removeEntry(owner, labelRow, 204);
  await owner.reload();
  await owner.locator("[data-create-entry]").waitFor();
  assert.equal(await labelRow.count(), 0);
}

async function readOnlyCatalog(tab, path, api, body) {
  const response = await tab.goto(path);
  assert.equal(response.status(), 200);
  await tab.locator("ul.catalog,.catalog-empty").first().waitFor({ state: "attached" });
  assert.equal(await tab.locator("[data-create-entry], ul.catalog button, [data-taxonomy-form]").count(), 0);
  const { csrf_token } = await (await tab.request.get(new URL("/auth/get-csrf-token/", api).href)).json();
  const denied = await tab.request.post(api, {
    data: body,
    headers: { "X-CSRF-TOKEN": csrf_token, Origin: new URL(api).origin },
  });
  assert.equal(denied.status(), 403);
}

export async function checkCatalogPermissions(owner, member, memberRow, { slug, project }, origin) {
  const settings = origin + "/" + slug + "/settings/projects/" + project.id + "/";
  const api = origin + "/api/workspaces/" + slug + "/projects/" + project.id + "/";
  const label = { name: "権限の確認", color: "#4411aa" },
    state = { ...label, group: "started" };
  async function inspect() {
    await readOnlyCatalog(member, settings + "states/", api + "states/", state);
    await readOnlyCatalog(member, settings + "labels/", api + "issue-labels/", label);
  }
  async function setRole(role) {
    const changed = owner.waitForResponse((r) => r.request().method() === "PATCH" && r.url().includes("/members/"));
    await memberRow.locator("select").selectOption(role);
    assert.equal((await changed).status(), 200);
  }
  await inspect();
  await setRole("5");
  await inspect();
  await setRole("15");
}
