import assert from "node:assert/strict";
import test from "node:test";
import { mkdir } from "node:fs/promises";
import { join } from "node:path";
import { chromium } from "playwright-core";
import {checkIssueRelationships} from "./issue-relationships.mjs";
import { checkSidebar } from "./sidebar.mjs";
import { checkProjectCollections } from "./project-collections.mjs";

test("project issue list, detail, layouts and URL-based peek on an isolated SQLite installation", async (t) => {
  const origin = process.env.PLANE_TEST_FRESH_URL;
  assert.ok(process.env.PLANE_TEST_SUITE === "issues" && origin);
  const browser = await chromium.launch({ channel: process.env.PLANE_TEST_BROWSER_CHANNEL });
  t.after(() => browser.close());
  const context = await browser.newContext({ viewport: { width: 1440, height: 950 }, locale: "ja-JP" });
  const page = await context.newPage(),
    request = context.request;
  const errors = [];
  page.on("pageerror", (e) => errors.push(e.message));
  const url = (path) => new URL(path, origin).href;
  async function call(method, path, data, guard = "web", form = false) {
    const csrf = await (
      await request.get(url(guard === "admin" ? "/api/instances/admins/csrf/" : "/auth/get-csrf-token/"))
    ).json();
    const result = await request.fetch(url(path), {
      method,
      headers: { "X-CSRF-TOKEN": csrf.csrf_token, Origin: origin, Accept: "application/json" },
      ...(form ? { form: { ...data, csrfmiddlewaretoken: csrf.csrf_token } } : { data }),
    });
    assert.ok(result.ok(), method + " " + path + " " + result.status() + " " + (await result.text()).slice(0, 260));
    return result;
  }
  const email = "issue-owner@example.test",
    password = "Issue-Read-Local-354!Example";
  assert.equal((await (await request.get(url("/api/instances/"))).json()).instance.is_setup_done, false);
  await call(
    "POST",
    "/api/instances/admins/sign-up/",
    { first_name: "結衣", last_name: "佐藤", company_name: "チーム", email, password },
    "admin",
    true
  );
  await call("POST", "/auth/sign-in/", { email, password, next_path: "/" }, "web", true);
  const actor = (await (await request.get(url("/api/users/session/"))).json()).user;
  await call("PATCH", "/api/users/me/", { display_name: "佐藤 結衣" });
  const slug = "design-team",
    workspace = "/api/workspaces/" + slug;
  await call("POST", "/api/workspaces/", { name: "開発チーム", slug, organization_size: "2-10" });
  await call("PATCH", workspace + "/backtask-mode/", { enabled: false });
  const project = await (
    await call("POST", workspace + "/projects/", { name: "顧客ポータル", identifier: "PORTAL" })
  ).json();
  const api = workspace + "/projects/" + project.id;
  const states = await (await request.get(url(api + "/states/"))).json();
  const itemState = states.find((state) => state.group === "started");
  const date = new Date();
  const localDate = (day) =>
    [date.getFullYear(), String(date.getMonth() + 1).padStart(2, "0"), String(day).padStart(2, "0")].join("-");
  const title = "顧客一覧の検索条件をページ更新後も保持する";
  const item = await (
    await call("POST", api + "/issues/", {
      name: title,
      state_id: itemState.id,
      priority: "high",
      assignee_ids: [actor.id],
      start_date: localDate(3),
      target_date: localDate(21),
      description_html:
        '<p class="editor-paragraph-block">担当者が絞り込みを設定したまま別のページに移動できるようにする。</p><p class="editor-paragraph-block" style="text-align: center;"><strong>確認項目</strong></p><ul class="list-disc pl-7 space-y-(--list-spacing-y)"><li class="not-prose space-y-2">ブラウザーの戻る操作で一覧を復元する。</li></ul>' ,
    })
  ).json();
  await Promise.all(
    [
      "招待メールの案内文を見直す",
      "アクセス権限の表示を調整する",
      "ファイル添付時の進捗を確認する",
      "ページ見出しの文字サイズを統一する",
    ].map((name, index) =>
      call("POST", api + "/issues/", {
        name,
        priority: ["none", "high", "medium", "low"][index],
        state_id: states.filter((s) => s.group !== "triage")[index].id,
        assignee_ids: index % 2 ? [] : [actor.id],
        target_date: localDate(15 + index),
      })
    )
  );
  const list = "/" + slug + "/projects/" + project.id + "/issues/";
  const openLink = page.getByRole("link", {
    name: project.identifier + "-" + item.sequence_id + " · " + title,
    exact: true,
  });
  async function shot(name) {
    const dir = process.env.PLANE_TEST_SCREENSHOT_DIR;
    if (!dir) return;
    await mkdir(dir, { recursive: true });
    await page.screenshot({ path: join(dir, name + ".png"), fullPage: true });
  }
  await page.goto(url(list));
  await openLink.waitFor();
  await page.locator(".compact-issue").filter({has:openLink}).getByRole("button", {name:"優先度",exact:true}).click();
  assert.equal(await page.getByRole("dialog").locator(":focus").getAttribute("name"),"priority");
  await page.keyboard.press("Escape");
  assert.equal(await page.getByRole("columnheader").count(),0);
  await shot("issue-list-desktop");
  await openLink.click();
  const detail = page.locator(".issue-detail");
  await detail.getByRole("heading", { name: title }).waitFor();
  await detail.getByText("ブラウザーの戻る操作で一覧を復元する。").waitFor();
  assert.equal(await detail.locator(".issue-description ul").evaluate(el=>getComputedStyle(el).listStyleType),"disc");
  const comment = detail.locator("form:has([name=comment])");
  await comment.getByRole("button",{name:"太字",exact:true}).click();
  await comment.locator("[name=comment]").pressSequentially("Review");
  await comment.getByRole("button",{name:"太字",exact:true}).click();
  await page.keyboard.insertText("フィルターとページ送りを確認しました。");
  await comment.locator("button[type=submit]").click();
  await detail.locator("[data-comment] strong").filter({hasText:"Review"}).waitFor();
  await detail.locator("[data-comment]").waitFor();
  const savedComment = detail.locator("[data-comment]").first();
  await savedComment.getByRole("button",{name:"編集",exact:true}).click();
  const editComment=savedComment.locator("[name=edit_comment]");
  await editComment.locator("strong").dblclick();
  await savedComment.getByRole("button",{name:"リンク",exact:true}).click();
  await savedComment.getByRole("textbox",{name:"URL",exact:true}).fill("https://example.test/review");
  await savedComment.getByRole("button",{name:"保存",exact:true}).click();
  const revisedComment=page.waitForResponse(r=>r.request().method()==="PATCH" && r.url().includes("/comments/"));
  await savedComment.locator("button[type=submit]").click();
  const revisionBody=(await (await revisedComment).json()).comment_html;
  assert.match(revisionBody, /<strong>/u);
  await savedComment.locator(".issue-comment-body a[href='https://example.test/review']").waitFor();
  await savedComment.locator(".issue-comment-body strong").filter({hasText:"Review"}).waitFor();
  await savedComment.locator(".reaction-add").click();
  await savedComment.locator(".reaction-search input").fill("いいね");
  const reacted=page.waitForResponse(r=>r.request().method()==="POST" && r.url().includes("/reactions/"));
  await savedComment.locator(".reaction-picker button").filter({hasText:"👍"}).first().click();
  assert.equal((await reacted).status(),201);
  await savedComment.locator(".reaction-pill").click();
  await savedComment.locator(".reaction-pill").waitFor({state:"hidden"});
  await detail.getByRole("button", { name: "アクティビティ", exact: true }).click();
  await detail.locator("[data-activity]").first().waitFor();
  assert.equal(await detail.locator("[data-comment]").count(), 0);
  await detail.getByRole("button", { name: "コメント", exact: true }).click();
  await detail.locator("[data-comment]").waitFor();
  await detail.getByRole("button", { name: "すべて", exact: true }).click();
  await detail.locator("[data-comment]").waitFor();
  await detail.getByRole("button", { name: "購読解除", exact: true }).click();
  await detail.getByRole("button", { name: "購読", exact: true }).click();
  await detail.getByRole("button", { name: "購読解除", exact: true }).waitFor();
  await shot("issue-detail-desktop");
  await detail.getByRole("button",{name:"編集 · 優先度",exact:true}).click();
  assert.equal(await page.evaluate(()=>document.activeElement?.getAttribute("name")),"priority");
  await page.keyboard.press("Escape");
  await detail.getByRole("button",{name:"編集 · 説明",exact:true}).click();
  assert.equal(await page.getByRole("dialog").locator(":focus").getAttribute("name"),"description");
  const richDialog=page.getByRole("dialog"), richBody=richDialog.locator("[name=description]");
  await richBody.locator("ul li").waitFor();
  assert.equal(await richBody.locator("strong").textContent(),"確認項目");
  const firstParagraph=richBody.locator("p").first();
  await firstParagraph.dblclick();
  const selectedText=await page.evaluate(()=>getSelection()?.toString());
  assert.ok(selectedText);
  await richDialog.getByRole("button",{name:"斜体",exact:true}).click();
  await firstParagraph.locator("em").filter({hasText:selectedText}).waitFor();
  const changedDescription=page.waitForResponse(r=>r.url().includes(item.id)&&r.request().method()==="PATCH");
  await richDialog.locator("button.issue-submit").click();
  assert.equal((await changedDescription).status(),204);
  await page.reload();
  await detail.locator(".issue-description em").filter({hasText:selectedText}).waitFor();
  const persisted=(await (await request.get(url(api+"/issues/"+item.id+"/"))).json()).description_html;
  assert.match(persisted, /<strong>確認項目<\/strong>/u);
  assert.match(persisted, /<ul class="list-disc pl-7 space-y-\(--list-spacing-y\)">/u);
  assert.match(persisted, /class="editor-paragraph-block" style="text-align: center;"/u);
  await page.goto(url(list + "?create=1"));
  const dialog = page.getByRole("dialog");
  await dialog.locator("[name=name]").fill("仕様の確認".repeat(45));
  if(!await dialog.locator("[name=description]").count())await dialog.locator(".create-description button").click();
  await dialog.locator("[name=description]").fill("試験用の本文\n実装後の確認");
  await shot("issue-create-desktop");
  const created = page.waitForResponse((r) => r.url().endsWith("/issues/") && r.request().method() === "POST");
  await dialog.locator("button.issue-submit").click();
  const response = await created;
  assert.equal(response.status(), 201);
  assert.match((await response.json()).description_html, /試験用の本文/u);
  await page.waitForFunction(() => !location.search.includes("create"));
  await page.goto(url(list + "?layout=kanban"));
  const card = page.locator(".issue-board-card").filter({ hasText: title });
  await card.waitFor();
  const moved = page.waitForResponse((r) => r.request().method() === "PATCH" && r.url().includes(item.id));
  await card.locator("select").selectOption(states.find((s) => s.group === "completed").id);
  assert.equal((await moved).status(), 204);
  await page.goto(url(list + "?layout=calendar"));
  await page.locator(".issue-calendar a").first().waitFor();
  await page.goto(url(list + "?layout=gantt"));
  await page.locator(".issue-timeline-track").first().waitFor();
  await page.goto(url(list + "?layout=spreadsheet"));
  await openLink.waitFor();
  assert.equal(await page.locator(".issue-table").getByRole("columnheader").count(),6);
  await call("PATCH", api + "/", { issue_list_panel_enabled: true });
  const filtered = list + "?q=" + encodeURIComponent("検索条件") + "&assignee=" + actor.id;
  await page.goto(url(filtered));
  await openLink.waitFor();
  assert.equal(await page.locator(".issue-row-title").count(), 1);
  await openLink.click();
  await page.waitForURL("**/*issue=*");
  await page.locator(".issue-peek").getByRole("heading", { name: title }).waitFor();
  await shot("issue-sheet-desktop");
  const pane = page.locator(".issue-peek");
  const size = await pane.boundingBox(),
    mainSize = await page.locator(".plane-main").boundingBox();
  assert.ok(Math.abs(size.width / mainSize.width - 0.5) < 0.035);
  await pane.locator("select").first().selectOption("modal");
  await page.locator(".issue-peek-layer[data-mode=modal]").waitFor();
  await pane.locator("select").first().selectOption("full_screen");
  await page.locator(".issue-peek-layer[data-mode=full_screen]").waitFor();
  await pane.locator("select").first().selectOption("side_peek");
  await page.keyboard.press("Escape");
  await page.waitForURL(url(filtered));
  await openLink.waitFor();
  assert.equal(await page.locator(".issue-row-title").count(), 1);
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(url(list));
  await openLink.waitFor();
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
  await shot("issue-list-mobile");
  await page.goto(url("/" + slug + "/browse/" + project.identifier + "-" + item.sequence_id + "/"));
  await detail.getByRole("heading", { name: title }).waitFor();
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
  await shot("issue-detail-mobile");
  await call("PATCH", api + "/", { cycle_view: true, module_view: true, page_view: true, issue_views_view: true });
  await checkProjectCollections(page, { origin, slug, project, item, shot });
  await checkSidebar(page, { slug, project, origin });
  await checkIssueRelationships(page,{origin,project,slug,item,call});
  const alternate=await(await call("POST",workspace+"/projects/",{name:"別のプロジェクト",identifier:"OTHER"})).json();
  await page.setViewportSize({width:1440,height:950});await page.goto(url(list+"?create=1"));
  await dialog.locator(".dialog-project").selectOption(alternate.id);
  await dialog.locator("[name=name]").fill("連続登録 1");await dialog.getByLabel("さらに作成").check();
  await dialog.locator("button.issue-submit").click();await dialog.getByRole("status").filter({hasText:"連続登録 1"}).waitFor();
  await dialog.locator("[name=name]").fill("連続登録 2");await dialog.locator("button.issue-submit").click();
  await dialog.getByRole("status").filter({hasText:"連続登録 2"}).waitFor();
  await dialog.locator("[name=name]").fill("送信前の原稿");
  await dialog.getByRole("button",{name:"下書きに保存"}).click();await dialog.waitFor({state:"detached"});
  const other=await (await request.get(url(workspace+"/projects/"+alternate.id+"/issues/"))).json();
  assert.deepEqual(other.results.map(issue=>issue.name).sort(),["連続登録 1","連続登録 2"]);
  const drafts=await(await request.get(url(workspace+"/draft-issues/"))).json();
  assert.ok((drafts.results??drafts).some(d=>d.name==="送信前の原稿" && (d.project_id??d.project)===alternate.id));

  assert.deepEqual(errors, []);
});
