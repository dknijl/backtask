import assert from "node:assert/strict";

export async function checkIssueRelationships(
  page,
  { origin, project, slug, item, call },
) {
  const projectApi =
    "/api/workspaces/" + slug + "/projects/" + project.id + "/";
  const issues = projectApi + "issues/",
    path = issues + item.id + "/";
  const local =
    origin +
    "/" +
    slug +
    "/projects/" +
    project.id +
    "/issues/" +
    item.id +
    "/";
  const create = async (name) =>
    await (await call("POST", issues, { name })).json();
  const parent = await create("親として選ぶ課題"),
    child = await create("既存の子課題"),
    other = await create("依存する課題");
  const section = (name) =>
    page
      .locator(".issue-related")
      .filter({ has: page.locator("summary", { hasText: name }) });
  const dialog = page.getByRole("dialog");
  async function expand(name) {
    const area = section(name);
    if (!(await area.evaluate((el) => el.open)))
      await area.locator("summary").click();
    return area;
  }
  async function choose(area, label, row, kind) {
    await area.getByRole("button", { name: label, exact: true }).click();
    if (kind) await dialog.locator("select").selectOption(kind);
    await dialog.locator("[name=related_issue_search]").fill(row.name);
    await dialog
      .getByRole("button", { name: new RegExp(row.name, "u") })
      .click();
    await dialog.waitFor({ state: "detached" });
    await area.getByRole("link", { name: new RegExp(row.name, "u") }).waitFor();
  }
  await page.goto(local);
  await page.locator(".issue-related").first().waitFor();
  let area = await expand("親");
  await choose(area, "親課題を追加", parent);
  area = await expand("子課題");
  await choose(area, "既存の課題を追加", child);
  await area.getByRole("button", { name: "子課題を追加", exact: true }).click();
  await dialog.locator("[name=title]").fill("新しく作る子課題");
  await dialog.getByRole("button", { name: "変更を保存", exact: true }).click();
  await area.getByRole("link", { name: "新しく作る子課題" }).waitFor();
  area = await expand("関連");
  await choose(area, "関連を追加", other, "blocking");
  area = await expand("リンク");
  await area.getByRole("button", { name: "リンクを追加", exact: true }).click();
  await dialog.locator("[name=url]").fill("https://example.test/runbook");
  await dialog.locator("[name=title]").fill("作業手順");
  await dialog.getByRole("button", { name: "変更を保存", exact: true }).click();
  await area.getByRole("link", { name: "作業手順" }).waitFor();
  assert.equal(
    await area.getByRole("link", { name: "作業手順" }).getAttribute("href"),
    "https://example.test/runbook",
  );
  await page.waitForFunction(async (endpoint) => {
    const rows=await (await fetch(endpoint)).json();
    return typeof rows[0]?.metadata?.url === "string";
  }, path+"issue-links/");
  const link=(await read(path+"issue-links/"))[0];
  // Restored pages may already carry crawler metadata; check both the original URL label and the preview.
  const icon="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jWSkAAAAASUVORK5CYII=";
  const preview=await call("PATCH",path+"issue-links/"+link.id+"/",{metadata:{title:"参考資料",favicon:icon}});
  assert.ok(preview.ok());
  await page.reload();
  area = await expand("リンク");
  await area.getByRole("link",{name:/作業手順.*参考資料/}).waitFor();
  await area.locator("img").waitFor();
  const copy=area.getByRole("button",{name:"リンクをコピー · 作業手順"});
  await copy.waitFor();
  if (page.context().browser().browserType().name() === "chromium") {
    await page.context().grantPermissions(["clipboard-read","clipboard-write"],{origin});
    await copy.click();
    assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),link.url);
  }
  area = await expand("親");
  await area.getByRole("link", { name: parent.name }).waitFor();
  await area.getByRole("button", { name: "親課題を削除" }).click();
  await area
    .getByRole("link", { name: parent.name })
    .waitFor({ state: "detached" });
  area = await expand("子課題");
  await area.getByRole("button", { name: new RegExp(child.name, "u") }).click();
  await area
    .getByRole("link", { name: child.name })
    .waitFor({ state: "detached" });
  area = await expand("関連");
  await area.getByRole("button", { name: new RegExp(other.name, "u") }).click();
  await area
    .getByRole("link", { name: new RegExp(other.name, "u") })
    .waitFor({ state: "detached" });
  area = await expand("リンク");
  await area.getByRole("button", { name: "編集 · 作業手順" }).click();
  await dialog.locator("[name=title]").fill("改訂手順");
  await dialog.getByRole("button", { name: "変更を保存", exact: true }).click();
  await area.getByRole("link", { name: "改訂手順" }).waitFor();
  await area
    .getByRole("button", { name: /改訂手順/u })
    .last()
    .click();
  await area
    .getByRole("link", { name: "改訂手順" })
    .waitFor({ state: "detached" });
  async function read(url) {
    return (await page.request.get(origin + url)).json();
  }
  assert.equal((await read(path)).parent_id, null);
  assert.equal((await read(issues + child.id + "/")).parent_id, null);
  assert.deepEqual((await read(path + "issue-relation/")).blocking, []);
  assert.deepEqual(await read(path + "issue-links/"), []);
  assert.equal(
    (await read(path + "sub-issues/")).sub_issues[0].name,
    "新しく作る子課題",
  );

  const colleague=await page.context().browser().newContext({locale:"ja-JP"});
  try {
    const client=colleague.request;
    const token=(await (await client.get(origin+"/auth/get-csrf-token/")).json()).csrf_token;
    const email="relationship-reader@example.test";
    const signup=await client.post(origin+"/auth/sign-up/",{form:{email,password:"isolated-fixture-password",csrfmiddlewaretoken:token},headers:{Origin:origin},maxRedirects:0});
    assert.equal(signup.status(),302);
    const person=(await (await client.get(origin+"/api/users/session/")).json()).user;
    await call("POST","/api/workspaces/"+slug+"/members/",{email,role:15});
    await call("POST",projectApi+"members/",{members:[{member_id:person.id,role:15}]});
    const created=await client.post(origin+issues,{data:{name:"Access scope"}, headers:{Origin:origin,"X-CSRFToken":token}});
    assert.equal(created.status(),201);
    const own=await created.json();
    const membership=(await read(projectApi+"members/")).find(row=>row.member.id===person.id);
    await call("PATCH",projectApi+"members/"+membership.id+"/",{role:5});
    await call("POST",issues+own.id+"/issue-links/",{url:"https://example.test/guide",title:"Read-only guide"});
    const guest=await colleague.newPage();
    await guest.goto(origin+"/"+slug+"/projects/"+project.id+"/issues/"+own.id+"/");
    const extras=guest.locator(".issue-related");
    await extras.first().waitFor();
    for (const summary of await extras.locator("summary").all()) await summary.click();
    await guest.getByRole("link",{name:"Read-only guide"}).waitFor();
    assert.equal(await extras.getByRole("button", {name:/編集|削除|追加/}).count(),0);
    await extras.getByRole("button", {name:"リンクをコピー · Read-only guide"}).waitFor();
    assert.equal((await client.get(origin+path+"issue-links/")).status(),404);
    await call("DELETE",projectApi+"members/"+membership.id+"/");
    assert.equal((await client.get(origin+issues+own.id+"/issue-links/")).status(),403);
  } finally {await colleague.close();}
}
