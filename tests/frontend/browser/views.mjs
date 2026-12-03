import assert from "node:assert/strict";

export async function checkViews(owner, colleague, slug, origin, issueName) {
  const editor = await owner.context().newPage();
  const reader = await colleague.context().newPage();
  try {
    await editor.goto(origin + "/" + slug + "/projects/");
    const side = editor.locator(".plane-side");
    await side.getByRole("button", { name: "その他", exact: true }).click();
    await side.locator('a[href$="/workspace-views/all-issues/"]').click();
    await editor.locator(".collection-bar .project-primary").click();
    await editor.locator('[name="view_name"]').fill("当番の未整理課題");
    await editor.locator('[name="view_priority"][value="none"]').check();
    await editor.locator("form:has([name=view_name]) button").click();
    await editor.getByRole("heading", { name: "当番の未整理課題" }).waitFor();
    const saved = editor.url();
    await editor.locator(".issue-row-title a").filter({hasText:issueName}).waitFor();
    assert.equal((await reader.goto(saved)).status(), 404);
    await editor.getByRole("button", { name: "編集", exact: true }).click();
    await editor.locator('[name="view_access"]').selectOption({ index: 1 });
    await editor.locator("form:has([name=view_name]) button").first().click();
    await editor.locator('[name="view_name"]').waitFor({ state: "detached" });
    assert.equal((await reader.goto(saved)).status(), 200);
    await reader.locator(".issue-row-title a").filter({hasText:issueName}).waitFor();
    assert.equal(await reader.getByRole("button", { name: "編集", exact: true }).count(), 0);
    await editor.locator(".collection-bar .project-primary").click();
    await editor.locator('[name="view_name"]').fill("別の保存ビュー");
    await editor.locator("form:has([name=view_name]) button").click();
    await editor.getByRole("heading",{name:"別の保存ビュー"}).waitFor();assert.notEqual(editor.url(),saved);
    await editor.goto(saved);await editor.getByRole("heading",{name:"当番の未整理課題"}).waitFor();
    return new URL(saved).pathname.split("/").findLast(Boolean);
  } finally {
    await reader.close();
    await editor.close();
  }
}
