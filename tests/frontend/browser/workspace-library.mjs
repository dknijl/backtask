import assert from "node:assert/strict";

export async function checkWorkspaceLibrary(owner, member, origin, slug, project) {
  const head = origin + "/" + slug + "/backtask/",
    api = origin + "/api/workspaces/" + slug + "/",
    projectApi = api + "projects/" + project.id + "/",
    ui = member.locator(".workspace-library");
  async function write(p, url, data, method = "POST", multipart = false) {
    const token = (await (await p.request.get(origin + "/auth/get-csrf-token/")).json()).csrf_token;
    const result = await p.request.fetch(url, {
      method,
      headers: { Origin: origin, "X-CSRF-TOKEN": token, Accept: "application/json" },
      ...(multipart ? { multipart: data } : { data }),
    });
    assert.ok(result.ok(), method + " " + url + " " + result.status());
    return result;
  }
  const p2 = await (
    await write(owner, api + "projects/", { name: "別の設計チーム", identifier: "UX", page_view: true })
  ).json();
  const person = (await (await member.request.get(origin + "/api/users/session/")).json()).user;
  await write(owner, api + "projects/" + p2.id + "/members/", { members: [{ member_id: person.id, role: 15 }] });
  const task = await (
    await write(owner, projectApi + "issues/", {
      name: "デザイン確認",
      start_date: "2026-12-02",
      target_date: "2026-12-06",
    })
  ).json();
  await write(owner, api + "projects/" + p2.id + "/issues/", {
    name: "デザイン確認（別チーム）",
    target_date: "2026-12-12",
  });
  const file = await (
    await write(
      owner,
      projectApi + "shared-files/",
      { kind: "file", file: { name: "デザイン要件.txt", mimeType: "text/plain", buffer: Buffer.from("資料") } },
      "POST",
      true
    )
  ).json();
  const goto = async (section) => {
    await member.goto(head + section + "/");
    await ui.locator(".library-count").waitFor();
  };
  await goto("search");
  await ui.getByRole("searchbox").fill("でざいん");
  await ui.getByRole("button", { name: "検索", exact: true }).click();
  const rows = ui.locator(".library-results li");
  await rows.getByRole("link", { name: "デザイン確認", exact: true }).waitFor();
  assert.ok((await rows.locator("mark").count()) >= 2);
  const pageURL = new URL(member.url());
  pageURL.searchParams.set("per_page", "1");
  await member.goto(pageURL.href);
  const pager = ui.locator(".library-pages");
  await pager.waitFor();
  const first = await rows.locator("article>a").first().getAttribute("href");
  await pager.locator("a").last().click();
  await pager.locator("span").filter({ hasText: "2 /" }).waitFor();
  assert.notEqual(await rows.locator("article>a").first().getAttribute("href"), first);
  await pager.locator("a").first().click();
  await pager.locator("span").filter({ hasText: "1 /" }).waitFor();
  assert.equal(await rows.locator("article>a").first().getAttribute("href"), first);
  pageURL.searchParams.delete("per_page");
  await member.goto(pageURL.href);
  await ui.locator("[name=library_project]").selectOption(project.id);
  await ui.getByRole("button", { name: "検索", exact: true }).click();
  await rows.getByRole("link", { name: "デザイン確認", exact: true }).waitFor();
  assert.equal(await rows.getByText("デザイン確認（別チーム）").count(), 0);
  const taskRow = rows.filter({ has: member.getByRole("link", { name: "デザイン確認", exact: true }) });
  await taskRow.getByRole("button", { name: "お気に入りに追加" }).click();
  await taskRow.getByRole("button", { name: "お気に入りから削除" }).waitFor();
  await taskRow.getByRole("button", { name: "購読", exact: true }).click();
  await taskRow.getByRole("button", { name: "購読解除" }).waitFor();
  await rows.getByRole("link", { name: "デザイン要件.txt" }).click();
  await member.getByRole("dialog").getByText("デザイン要件.txt", { exact: true }).first().waitFor();
  await goto("watching");
  const watch = rows.filter({ has: member.getByRole("link", { name: "デザイン確認", exact: true }) });
  await watch.getByRole("button", { name: "自分用のメモ" }).click();
  await watch.getByRole("textbox").fill("フォロー理由は自分だけ");
  await watch.getByRole("button", { name: "保存", exact: true }).click();
  await watch.locator(".watch-note").getByText("フォロー理由は自分だけ").waitFor();
  const adminRows = await (await owner.request.get(api + "backtask-library/watching/")).json();
  // Creating a work item subscribes its author. Their memo must not contain the colleague's text.
  assert.equal(adminRows.results.find((r) => r.id === task.id).note, null);
  await watch.getByRole("button", { name: "購読解除" }).click();
  await watch.waitFor({ state: "detached" });
  await goto("favorites");
  await taskRow.getByRole("button", { name: "購読", exact: true }).click();
  await taskRow.getByRole("button", { name: "購読解除" }).waitFor();
  await goto("watching");
  await watch.waitFor();
  assert.equal(await watch.locator(".watch-note").count(), 0);
  await goto("favorites");
  await rows.getByRole("link", { name: "デザイン確認", exact: true }).click();
  await member.locator(".issue-detail").first().waitFor();
  const direct = member.url();
  await goto("recent");
  await rows.getByRole("link", { name: "デザイン確認", exact: true }).waitFor();
  await goto("gantt");
  await ui.locator(".cross-gantt-row").filter({ hasText: "デザイン確認（別チーム）" }).waitFor();
  await ui.locator("[name=library_project]").selectOption(project.id);
  await ui.getByRole("button", { name: "検索", exact: true }).click();
  await ui.locator(".cross-gantt-row").filter({ hasText: "デザイン確認" }).waitFor();
  assert.equal(await ui.locator(".cross-gantt-row").filter({ hasText: "別チーム" }).count(), 0);
  await write(owner, projectApi + "backtask-attributes/display/", { shared_files: false, gantt: false }, "PATCH");
  const files = await (await member.request.get(api + "backtask-library/search/?kind=file&project=" + project.id)).json();
  assert.ok(files.results.every((file) => ["issue", "wiki", "document"].includes(file.source)));
  const gantt = await (await member.request.get(api + "backtask-library/gantt/")).json();
  assert.ok(!gantt.results.some((row) => row.project_id === project.id));
  assert.equal((await member.request.get(api + "backtask-library/gantt/?project=" + project.id)).status(), 404);
  assert.equal((await member.request.get(projectApi + "shared-files/" + file.id + "/content/")).status(), 404);
  await write(owner, projectApi + "backtask-attributes/display/", { shared_files: true, gantt: true }, "PATCH");
  // Keep a second, still-readable project so every result count reflects only current memberships.
  const roster = await (await owner.request.get(projectApi + "members/")).json(),
    membership = roster.find((r) => r.member.id === person.id);
  await write(owner, projectApi + "members/" + membership.id + "/", {}, "DELETE");
  for (const name of ["favorites", "watching", "recent", "search", "gantt"]) {
    const result = await (await member.request.get(api + "backtask-library/" + name + "/")).json();
    assert.ok(!result.results.some((r) => r.project_id === project.id));
    if (["watching", "favorites", "recent"].includes(name)) assert.equal(result.total, 0);
  }
  assert.ok([403, 404].includes((await member.request.get(direct)).status()));
  assert.ok(
    [403, 404].includes((await member.request.get(projectApi + "shared-files/" + file.id + "/content/")).status())
  );
  await goto("gantt");
  await ui.locator(".cross-gantt-row").filter({ hasText: "デザイン確認（別チーム）" }).waitFor();
  assert.equal(await ui.locator(".cross-gantt-row").count(), 1);
}
