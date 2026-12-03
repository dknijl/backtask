import {dropFiles} from "./file-drop.mjs";
import assert from "node:assert/strict";
import { join } from "node:path";
import test from "node:test";
import { launchBrowser } from "./engines.mjs";
import { editorTeam } from "./editor-team.mjs";

test("issue creation attaches bytes and notifies an explicit reader, then supports quoting, navigation and revocation", async (t) => {
  const origin = process.env.PLANE_TEST_FRESH_URL;
  const browser = await launchBrowser();
  t.after(() => browser.close());
  const a = await browser.newContext({ locale: "ja-JP" }),
    b = await browser.newContext({ locale: "ja-JP" });
  const { slug, project, person, base } = await editorTeam(a, b, origin);
  const owner = (await (await a.request.get(origin + "/api/users/session/")).json()).user;
  const api = origin + base + "projects/" + project.id + "/",
    root = origin + "/" + slug + "/projects/" + project.id + "/";
  const page = await b.newPage(),
    other = await a.newPage(),
    errors = [];
  page.on("pageerror", (e) => errors.push(e.message));
  page.setDefaultTimeout(7000);
  async function send(ctx, url, method, data, expect) {
    const token = (await (await ctx.request.get(origin + "/auth/get-csrf-token/")).json()).csrf_token;
    const res = await ctx.request.fetch(url, {
      method,
      data,
      headers: { Accept: "application/json", Origin: origin, "X-CSRF-TOKEN": token },
    });
    assert.equal(res.status(), expect, method + " " + url + " " + (await res.text()).slice(0, 200));
    return res;
  }
  const bytes = Buffer.from("引継ぎの仕様\n読んでください");
  await page.goto(root + "issues/?create=1");
  const form = page.getByRole("dialog");
  await form.locator("[name=name]").fill("確認用の仕様書");
  await form
    .locator("details")
    .filter({ has: page.getByText("通知先", { exact: true }) })
    .locator("summary")
    .click();
  await form.locator('[name=notify_ids][value="' + owner.id + '"]').check();
  const parent = form.locator("details").filter({ has: page.getByRole("searchbox", { includeHidden: true }) });
  await parent.locator("summary").click();
  await parent.getByRole("searchbox").fill("編集者レビュー");
  await parent.getByRole("radio", { name: "編集者レビュー" }).check();
  await dropFiles(page,form.locator(".issue-editor"),[{ name: "仕様書.txt", mimeType: "text/plain", buffer: bytes }]);
  let release;
  const paused = new Promise((resolve) => (release = resolve));
  const uploadRoute = "**/api/assets/v2/uploads/**";
  await page.route(
    uploadRoute,
    async (route) => {
      await paused;
      await route.abort().catch(() => {});
    },
    { times: 1 }
  );
  const started = page.waitForRequest((req) => req.method() === "POST" && req.url().includes("/assets/v2/uploads/"));
  await form.getByRole("button", { name: "保存", exact: true }).click();
  await started;
  await form.getByRole("progressbar").waitFor();
  await page.keyboard.press("Escape");
  assert.ok(await form.isVisible());
  await form.getByRole("button", { name: "キャンセル", exact: true }).click();
  release();
  await form.getByRole("progressbar").waitFor({ state: "detached" });
  assert.equal(await form.locator("[name=name]").inputValue(), "確認用の仕様書");
  const pendingItems = await (await b.request.get(api + "issues/")).json();
  assert.ok(!pendingItems.results.some((row) => row.name === "確認用の仕様書"));
  await form.getByRole("button", { name: "保存", exact: true }).click();
  await form.waitFor({ state: "hidden" });
  await page
    .getByRole("link", { name: /確認用の仕様書/ })
    .first()
    .click();
  await page.locator(".issue-headline").getByText("確認用の仕様書").waitFor();
  const permalink = page.url().split("?")[0],
    key = permalink.split("/").at(-2);
  await b.grantPermissions(["clipboard-read", "clipboard-write"], { origin });
  await page.getByRole("button", { name: "課題番号をコピー" }).click();
  assert.equal(await page.evaluate(() => navigator.clipboard.readText()), key);
  const entries = (await (await b.request.get(api + "issues/")).json()).results,
    item = entries.find((r) => r.name === "確認用の仕様書"),
    parentRow = entries.find((r) => r.name === "編集者レビュー");
  assert.equal(item.parent_id, parentRow.id);
  const box = page.locator(".issue-attachments");
  const file = box.getByRole("link", { name: "仕様書.txt" });
  assert.deepEqual(await (await b.request.get(origin + (await file.getAttribute("href")))).body(), bytes);
  await box.getByRole("button", { name: "プレビュー", exact: true }).click();
  await box.locator("pre").getByText("引継ぎの仕様").waitFor();
  await page.locator(".issue-head-actions").getByRole("button", { name: "お気に入りに追加" }).click();
  await page.locator(".issue-head-actions").getByRole("button", { name: "お気に入りから削除" }).click();
  await page.locator(".issue-head-actions").getByRole("button", { name: "お気に入りに追加" }).waitFor();
  const filtered=root+"issues/?q="+encodeURIComponent("確認")+"&order_by=sequence_id";
  await send(a,api+"issues/","POST",{name:"確認する手順"},201);
  await page.goto(filtered);await page.getByRole("link",{name:/確認用の仕様書/}).first().click();
  await page.getByRole("link",{name:"次の課題"}).click();await page.locator(".issue-headline").getByText("確認する手順").waitFor();
  assert.equal(new URL(await page.locator(".issue-back").getAttribute("href"),origin).searchParams.get("q"),"確認");
  await page.locator(".issue-back").click();await page.waitForURL(u=>u.pathname.endsWith("/issues/") && u.searchParams.get("q")==="確認");
  await page.goto(permalink);
  await page.getByRole("link", { name: "前の課題" }).click();
  await page.locator(".issue-headline").getByText("編集者レビュー").waitFor();
  await page.getByRole("link", { name: "次の課題" }).click();
  await page.locator(".issue-headline").getByText("確認用の仕様書").waitFor();
  const notes = await (await a.request.get(origin + base + "users/notifications/")).json();
  assert.equal(
    notes.filter(
      (r) =>
        r.entity_identifier === item.id &&
        r.data.issue_activity.verb === "created" &&
        r.data.issue_activity.field == null
    ).length,
    1
  );
  await other.goto(permalink);
  const initial = await (
    await send(a, api + "issues/" + item.id + "/comments/", "POST", { comment_html: "<p>冒頭の仕様を確認</p>" }, 201)
  ).json();
  await other.bringToFront();await page.bringToFront();
  const row = page.locator('[data-comment="' + initial.id + '"]');
  await row.getByRole("button", { name: "引用して返信" }).click({timeout:16000});
  const editor = page.locator("[name=comment][contenteditable=true]");
  await editor.press("Control+End");
  await editor.press("Enter");
  await editor.press("End");
  await editor.pressSequentially(" reviewed");
  const composer = page.locator("form").filter({ has: editor });
  await composer.getByRole("button", { name: "メンション" }).click();
  await composer.getByRole("button", { name: "@" + owner.display_name, exact: true }).click();
  const png = Buffer.from(
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a+C8AAAAASUVORK5CYII=",
    "base64"
  );
  await dropFiles(page,composer.locator(".issue-rich-editor"),[{ name: "確認.png", mimeType: "image/png", buffer: png }]);
  const preview = composer.locator(".ProseMirror img");
  await preview.waitFor();
  const imageUrl = origin + (await preview.getAttribute("src"));
  assert.equal((await a.request.get(imageUrl)).status(), 403, "staged comment image is private to uploader");
  await composer.locator("button[type=submit]").click();
  await page.locator(".issue-comment-body blockquote").filter({ hasText: "冒頭の仕様を確認" }).waitFor();
  await other.goto(
    await row
      .locator('a[href*="#comment-"]')
      .getAttribute("href")
      .then((h) => origin + h)
  );
  await other.locator("#comment-" + initial.id + ":focus").waitFor();
  await page.getByRole("button",{name:"課題を編集",exact:true}).click();
  const editing=page.getByRole("dialog").locator("form.issue-editor");
  const revised=Buffer.from("編集中に追加した添付\n");
  await dropFiles(page,editing,[{name:"変更記録.txt",mimeType:"text/plain",buffer:revised}]);
  await editing.locator("button.issue-submit").click();
  await editing.waitFor({state:"detached"});
  const revisedLink=box.getByRole("link",{name:"変更記録.txt",exact:true});
  await revisedLink.waitFor();
  const protectedUrl=new URL(await revisedLink.getAttribute("href"),origin).href;
  assert.deepEqual(await (await b.request.get(protectedUrl)).body(),revised);
  const extra=Buffer.from("課題詳細の添付ファイル");
  await dropFiles(page,box,[{name:"詳細A.txt",mimeType:"text/plain",buffer:extra},{name:"詳細B.txt",mimeType:"text/plain",buffer:extra}]);
  const grants="**/issues/"+item.id+"/attachments/";
  await page.route(grants,route=>{
    if(route.request().method()==="POST" && route.request().postDataJSON().name==="詳細B.txt")
      return route.fulfill({status:422,contentType:"application/json",body:"{}"});
    return route.fallback();
  });
  await box.locator('button[type=submit]').click();
  await box.getByRole("alert").waitFor();
  await box.getByRole("link",{name:"詳細A.txt",exact:true}).waitFor();
  await page.unroute(grants);
  await box.locator('button[type=submit]').click();
  for(const name of ["詳細A.txt","詳細B.txt"]){
    const url=await box.getByRole("link",{name,exact:true}).getAttribute("href");
    assert.deepEqual(await (await b.request.get(new URL(url,origin).href)).body(),extra);
  }
  const anonymous=await browser.newContext();
  try {assert.equal((await anonymous.request.get(protectedUrl)).status(),401)} finally {await anonymous.close()}
  await box.getByRole("button", { name: "削除 · 仕様書.txt" }).click();
  await box.getByRole("button", { name: "確認", exact: true }).click();
  await file.waitFor({ state: "detached" });
  await other.reload();
  await other.waitForFunction(() => document.querySelector(".issue-comment-body img")?.naturalWidth > 0);
  assert.deepEqual(await (await a.request.get(imageUrl)).body(), png);
  const mentioned = await (await a.request.get(origin + base + "users/notifications/?mentioned=true")).json();
  assert.equal(mentioned.filter((r) => r.sender.endsWith(":mentioned") && r.entity_identifier === item.id).length, 1);
  await page.getByRole("button", { name: "課題を編集", exact: true }).click();
  const edit = page.getByRole("dialog");
  const viewport = page.viewportSize();
  const start = edit.getByLabel("開始日", {exact:true});
  const due = edit.getByLabel("期限", {exact:true});
  await start.fill("2026-12-01");
  await due.fill("2027-01-09");
  assert.equal(await start.getAttribute("max"), "2027-01-09");
  assert.equal(await due.getAttribute("min"), "2026-12-01");
  for (const width of [1280, 390, 320]) {
    await page.setViewportSize({width, height:844});
    const [left, right] = await Promise.all([start.boundingBox(), due.boundingBox()]);
    assert.ok(left && right && left.x + left.width <= right.x && Math.abs(left.y - right.y) < 1,
      "Start and due dates should share a row in chronological order at width " + width);
    assert.ok(await edit.evaluate(el => el.scrollWidth <= el.clientWidth + 1), "Edit dialog overflow at " + width);
    if (process.env.PLANE_TEST_SCREENSHOT_DIR) {
      await edit.screenshot({path:join(process.env.PLANE_TEST_SCREENSHOT_DIR, "issue-edit-dates-" + width + ".png")});
    }
  }
  await start.focus();
  for (let i = 0; i < 8 && await start.evaluate(el => el === document.activeElement); i++) await page.keyboard.press("Tab");
  assert.ok(await due.evaluate(el => el === document.activeElement), "Tab proceeds from start to due date");
  await page.setViewportSize(viewport);
  await edit.locator("input[name=name]").fill("編集を継続");
  const old = item.updated_at;
  await send(a, api + "issues/" + item.id + "/", "PATCH", { name: "変更済み" }, 204);
  await send(b, api + "issues/" + item.id + "/", "PATCH", { base_updated_at: old, name: "古い変更" }, 409);
  assert.equal((await (await b.request.get(api + "issues/" + item.id + "/")).json()).name, "変更済み");
  await edit.locator("button[type=submit]").click();
  await edit.getByRole("button", { name: "最新の版を確認" }).click();
  await edit.getByText("変更済み", { exact: true }).waitFor();
  assert.equal(await edit.locator("input[name=name]").inputValue(), "編集を継続");
  await edit.getByRole("button", { name: "この版を基準に編集を続ける" }).click();
  await edit.locator("button[type=submit]").click();
  await edit.waitFor({ state: "hidden" });
  const stored = await (await b.request.get(api + "issues/" + item.id + "/")).json();
  assert.equal(stored.name, "編集を継続");
  assert.equal(stored.start_date, "2026-12-01");
  assert.equal(stored.target_date, "2027-01-09");
  const fileToken = (await (await a.request.get(origin + "/auth/get-csrf-token/")).json()).csrf_token;
  const shared = await a.request.post(api + "shared-files/", {
    headers: { "X-CSRF-TOKEN": fileToken, Origin: origin, Accept: "application/json" },
    multipart: {
      kind: "file",
      issue: item.id,
      file: { name: "合意済みの仕様.txt", mimeType: "text/plain", buffer: bytes },
    },
  });
  assert.equal(shared.status(), 201);
  const sharedId = (await shared.json()).id;
  await page.reload();
  await page.locator(".issue-shared").getByRole("link", { name: "合意済みの仕様.txt" }).click();
  await page.getByRole("dialog").getByRole("heading", { name: "合意済みの仕様.txt" }).waitFor();
  assert.deepEqual(await (await b.request.get(api + "shared-files/" + sharedId + "/content/")).body(), bytes);
  await send(a, origin + "/api/users/me/profile/", "PATCH", { language: "en" }, 200);
  await other.goto(permalink);
  await other.getByRole("button", { name: "Copy issue identifier" }).waitFor();
  assert.equal(await other.locator("html").getAttribute("lang"), "en");
  await other.getByRole("button", { name: "Mention", exact: true }).waitFor();
  const roster = await (await a.request.get(api + "members/")).json();
  const editorMembership = roster.find((m) => m.member.id === person.id);
  await send(a, api + "members/" + editorMembership.id + "/", "DELETE", {}, 204);
  assert.equal((await b.request.get(imageUrl)).status(), 403);
  assert.deepEqual(errors, []);
});
