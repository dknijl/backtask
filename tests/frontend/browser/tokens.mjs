import assert from "node:assert/strict";

export async function checkTokens(user, { slug, project }, issue, origin) {
  await user.goto(origin + "/settings/profile/");
  await user.locator('a[href="/settings/profile/api-tokens/"]').click();
  await user.getByRole("button",{name:"アクセストークンを追加"}).click();
  await user.locator("[name=token_label]").fill("Local test");
  await user.locator("form:has([name=token_label]) button").click();
  const secret = await user.locator("[name=issued_token]").inputValue();
  const url = origin + "/api/v1/workspaces/" + slug + "/projects/" + project.id + "/work-items/" + issue.id + "/";
  const headers = { "X-Api-Key": secret };
  const read = await user.request.get(url, { headers });
  assert.equal(read.status(), 200);
  assert.equal((await read.json()).id, issue.id);
  await user.reload();
  const row = user.getByRole("listitem").filter({ hasText: "Local test" });
  await row.waitFor();
  assert.equal(await user.locator("[name=issued_token]").count(), 0);
  await row.getByRole("button", { name: "削除", exact: true }).click();
  await row.getByRole("button", { name: "確認", exact: true }).click();
  await row.waitFor({ state: "detached" });
  assert.equal((await user.request.get(url, { headers })).status(), 403);
}
