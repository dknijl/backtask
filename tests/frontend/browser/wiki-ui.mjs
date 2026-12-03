import {dropFiles} from "./file-drop.mjs";
import {checkPdfPreview, twoPagePdf} from "./document-preview.mjs";
import assert from "node:assert/strict";
import test from "node:test";
import { mkdir } from "node:fs/promises";
import { join } from "node:path";
import { downloadBytes, launchBrowser } from "./engines.mjs";
import { checkWorkspaceLibrary } from "./workspace-library.mjs";
import { checkDocumentLibrary } from "./document-library.mjs";
import { editorTeam } from "./editor-team.mjs";

test("two Wiki editors use stable links, protected attachments, conflicts, version restore and trash", async (t) => {
  const origin = process.env.PLANE_TEST_FRESH_URL;
  assert.ok(process.env.PLANE_TEST_SUITE === "wiki" && origin);
  const browser = await launchBrowser();
  t.after(() => browser.close());
  const a = await browser.newContext({ locale: "ja-JP" }),
    b = await browser.newContext({ locale: "ja-JP" });
  const owner = await a.newPage(),
    member = await b.newPage(),
    errors = [];
  for (const p of [owner, member]) {
    p.setDefaultTimeout(10000);
    p.on("pageerror", (e) => errors.push(e.message));
  }
  const { slug, project, base } = await editorTeam(a, b, origin);
  const home = origin + "/" + slug + "/projects/" + project.id + "/wiki/",
    api = origin + base + "projects/" + project.id + "/wiki/";
  const button = (p, name) => p.getByRole("button", { name, exact: true });
  const edit = (p) => button(p, "編集").click(),
    save = (p) => button(p, "保存").click();
  const body = (p) => p.locator("textarea[name=wiki_body]"),
    doc = (p) => p.locator("[data-wiki-body]");
  const heading = (p, name) => p.locator(".wiki-document h1").filter({ hasText: name }).waitFor();
  const choice = async (p, value) => {
    await p.locator("[name=wiki_title]").fill(value);
    await body(p).fill("本文 " + value);
  };
  async function create(p, title, options = {}) {
    await button(p, "ページを追加").click();
    await choice(p, title);
    if (options.parent) await p.locator("[name=wiki_parent]").selectOption(options.parent);
    if (options.private) await p.locator("[name=wiki_visibility]").selectOption("private");
    await save(p);
    await heading(p, title);
    return new URL(p.url()).pathname.split("/").filter(Boolean).at(-1);
  }
  async function detail(id, ctx = a) {
    const res = await ctx.request.get(api + id + "/");
    assert.ok(res.ok());
    return res.json();
  }
  await owner.goto(home);
  await owner.getByRole("heading", { name: "まだページがありません" }).waitFor();
  const title = "日本語の仕様",
    nextTitle = "設計ガイド",
    draft = "# 受け入れ条件\n\n保存してから確認。\n";
  await button(owner, "ページを追加").click();
  await owner.locator("[name=wiki_title]").fill(title);
  await body(owner).fill(draft);
  await owner.locator("[name=wiki_tags]").fill("設計, 製品");
  await body(owner).press("End");
  await button(owner, "リンク").click();
  await owner.locator(".wiki-links input").fill("編集者レビュー");
  await owner.locator(".wiki-links button").filter({ hasText: "編集者レビュー" }).click();
  await button(owner, "プレビュー").click();
  await owner.locator("[data-wiki-preview] h1").filter({ hasText: "受け入れ条件" }).waitFor();
  await save(owner);
  await heading(owner, title);
  const stable = owner.url(),
    id = new URL(stable).pathname.split("/").filter(Boolean).at(-1);
  await owner.reload();
  await doc(owner)
    .getByRole("link", { name: /編集者レビュー/ })
    .waitFor();
  await owner.locator(".wiki-crosslinks a").filter({ hasText: "編集者レビュー" }).waitFor();
  const target = await owner.locator(".wiki-outline a").getAttribute("href");
  await owner.locator(".wiki-outline a").click();
  assert.equal(decodeURIComponent(new URL(owner.url()).hash), target);
  assert.equal(await owner.locator(".wiki-prose [id]").first().getAttribute("id"), target.slice(1));
  await member.goto(stable);
  await edit(member);
  await body(member).fill(draft + "別メンバーの追記");
  await edit(owner);
  await owner.locator("[name=wiki_title]").fill(nextTitle);
  await body(owner).fill(draft + "所有者が追加");
  await save(owner);
  await heading(owner, nextTitle);
  await save(member);
  await member.getByRole("alert").filter({ hasText: "編集中にページが更新" }).waitFor();
  await member.locator(".wiki-diff [data-change=remove]").filter({ hasText: "所有者が追加" }).waitFor();
  await button(member, "差分を確認して下書きの編集を続ける").click();
  await body(member).fill(draft + "所有者が追加\n別メンバーの追記");
  await save(member);
  await heading(member, nextTitle);
  assert.equal((await detail(id)).version, 3);
  assert.equal(new URL(member.url()).pathname, new URL(stable).pathname);
  await button(member, "お気に入りに追加").click();
  await button(member, "お気に入りから削除").waitFor();
  await button(member, "購読").click();
  await button(member, "購読解除").waitFor();
  const prefs = await detail(id, b);
  assert.ok(prefs.starred && prefs.watching);
  assert.equal((await detail(id)).watching, false);
  await owner.goto(stable);
  await button(owner, "バージョン履歴").click();
  await owner.locator("[name=wiki_version_from]").selectOption("1");
  await owner.locator(".wiki-history .wiki-diff [data-change=add]").filter({ hasText: "別メンバー" }).waitFor();
  await button(owner, "復元 · v1").click();
  await button(owner, "確認").click();
  await heading(owner, title);
  assert.equal((await detail(id)).version, 4);
  const png = Buffer.from(
      "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jq1sAAAAASUVORK5CYII=",
      "base64"
    ),
    filename = "設計図.png";
  await dropFiles(owner,owner.locator(".wiki-attachments"),[{ name: filename, mimeType: "image/png", buffer: png }]);
  const downloadLink = owner.locator(".wiki-file a[download]");
  await downloadLink.waitFor();
  const [download] = await Promise.all([owner.waitForEvent("download"), downloadLink.click()]);
  assert.deepEqual(await downloadBytes(download), png);
  const pdfName = "Wiki添付文書.pdf";
  await dropFiles(owner, owner.locator(".wiki-attachments"), [{name:pdfName, mimeType:"application/pdf", buffer:twoPagePdf()}]);
  await checkPdfPreview(owner, pdfName);
  const pdfRow = owner.locator(".wiki-file").filter({hasText:pdfName});
  await pdfRow.getByRole("button", {name:"削除 "+pdfName}).click();
  await pdfRow.getByRole("button", {name:"確認", exact:true}).click();
  await pdfRow.waitFor({state:"detached"});
  await edit(owner);
  await body(owner).focus();
  await body(owner).press("ControlOrMeta+End");
  await button(owner, filename).click();
  await save(owner);
  await doc(owner).locator("img").waitFor();
  await member.goto(stable);
  await doc(member).locator("img").waitFor();
  assert.equal(
    await doc(member)
      .locator("img")
      .evaluate((img) => img.naturalWidth),
    1
  );
  const [pdf] = await Promise.all([
    member.waitForEvent("download"),
    member.locator(".wiki-actions a").filter({ hasText: "PDF" }).click(),
  ]);
  assert.equal((await downloadBytes(pdf)).subarray(0, 5).toString(), "%PDF-");
  const child = await create(owner, "会議の記録", { parent: id });
  await owner.goto(stable);
  await edit(owner);
  assert.equal(await owner.locator('[name=wiki_parent] option[value="' + child + '"]').count(), 0);
  await button(owner, "キャンセル").click();
  await button(owner, "削除").click();
  await button(owner, "確認").click();
  await owner.getByRole("alert").filter({ hasText: "先に子ページを移動" }).waitFor();
  await owner.goto(home + child + "/");
  await edit(owner);
  await owner.locator("[name=wiki_parent]").selectOption({ label: "Wiki" });
  await save(owner);
  await heading(owner, "会議の記録");
  assert.equal((await detail(child)).parent_id, null);
  await owner.goto(stable);
  await owner.locator(".wiki-search input").fill("保存してから");
  await owner.locator(".wiki-tree a").filter({ hasText: title }).waitFor();
  assert.equal(await owner.locator(".wiki-tree a").filter({ hasText: "会議の記録" }).count(), 0);
  await owner.locator(".wiki-tag-select select").selectOption("設計");
  await owner.locator(".wiki-tree a").filter({ hasText: title }).waitFor();
  const file = (await detail(id)).attachments[0];
  await edit(owner);
  await owner.locator("[name=wiki_visibility]").selectOption("private");
  await save(owner);
  await heading(owner, title);
  const privatePage = await member.goto(stable);
  assert.equal(privatePage.status(), 404);
  await member.locator("h1").first().waitFor();
  assert.ok(!(await member.locator("body").innerText()).includes(title));
  assert.equal((await b.request.get(origin + file.url)).status(), 404);
  assert.equal((await b.request.get(api + id + "/pdf/")).status(), 404);
  await owner.locator(".wiki-file button").first().click();
  await owner.locator(".wiki-file").getByRole("button", { name: "確認", exact: true }).click();
  await owner.locator(".wiki-file").waitFor({ state: "hidden" });
  assert.equal((await a.request.get(origin + file.url)).status(), 404);
  await button(owner, "削除").click();
  await button(owner, "確認").click();
  await owner.waitForURL(/deleted=1/);
  await owner.locator(".wiki-tree small").filter({ hasText: "復元期限" }).waitFor();
  const restored = owner.waitForResponse((r) => r.url().endsWith(id + "/restore/") && r.request().method() === "POST");
  await owner.locator(".wiki-tree button").filter({ hasText: "復元" }).click();
  assert.ok((await restored).ok());
  await owner.goto(stable);
  await heading(owner, title);
  await edit(owner);
  await body(owner).fill("復元可能な下書き");
  await owner.waitForFunction(() => Object.values(localStorage).some((v) => String(v).includes("復元可能な下書き")));
  owner.once("dialog", (dialog) => dialog.accept());
  await owner.reload();
  await edit(owner);
  assert.equal(await body(owner).inputValue(), "復元可能な下書き");
  owner.once("dialog", (dialog) => dialog.accept());
  await button(owner, "キャンセル").click();
  for (const width of [1440, 390]) {
    await owner.setViewportSize({ width, height: 920 });
    await doc(owner).waitFor();
    assert.ok(await owner.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), String(width));
    if (process.env.PLANE_TEST_SCREENSHOT_DIR) {
      await mkdir(process.env.PLANE_TEST_SCREENSHOT_DIR, { recursive: true });
      await owner.screenshot({ path: join(process.env.PLANE_TEST_SCREENSHOT_DIR, "wiki-" + width + ".png") });
    }
  }
  await owner.setViewportSize({ width: 1280, height: 940 });
  await owner.goto(home);
  await member.goto(home);
  assert.equal(await member.locator(".wiki-header").getByRole("button", { name: "インポート" }).count(), 0);
  await owner.locator(".wiki-header").getByRole("button", { name: "インポート" }).click();
  const importer = owner.locator(".wiki-import"),
    manifest = {
      source: "backlog",
      pages: [
        {
          source_id: "handbook",
          title: "移行した手順書",
          body: "# 手順\n![画像](attachment:diagram)\n[次のページ](wiki:appendix)",
          attachments: [{ source_id: "diagram", name: filename, content_base64: png.toString("base64") }],
        },
        { source_id: "appendix", title: "", body: "補遺" },
      ],
    };
  const chooseManifest = () =>
    importer
      .locator("[name=wiki_manifest]")
      .setInputFiles({
        name: "backlog.json",
        mimeType: "application/json",
        buffer: Buffer.from(JSON.stringify(manifest)),
      });
  await chooseManifest();
  await button(importer, "プレビュー").click();
  await importer.locator("tbody tr").filter({ hasText: "handbook" }).waitFor();
  assert.ok(!(await (await a.request.get(api)).json()).pages.some((p) => p.title === "移行した手順書"));
  await button(importer, "インポート").click();
  await button(importer, "確認").click();
  await button(importer, "再試行 (1)").waitFor();
  const imported = await importer.locator("tr").filter({ hasText: "handbook" }).locator("a").getAttribute("href");
  const [mapping] = await Promise.all([
    owner.waitForEvent("download"),
    button(importer, "エクスポート · JSON").click(),
  ]);
  const report = JSON.parse((await downloadBytes(mapping)).toString("utf8"));
  assert.equal(report.totals.failed, 1);
  assert.equal(report.totals.images, 1);
  assert.ok(report.results.find((r) => r.source_id === "handbook").mapping.attachments.diagram);
  manifest.pages[1].title = "移行した補遺";
  await chooseManifest();
  const retryReq = owner.waitForRequest((r) => r.url().endsWith("/wiki/import/") && r.method() === "POST");
  await button(importer, "再試行 (1)").click();
  assert.deepEqual((await retryReq).postDataJSON().retry_only, ["appendix"]);
  await importer.locator("tr").filter({ hasText: "appendix" }).locator("a").waitFor();
  await member.goto(origin + imported);
  await doc(member).locator("img").waitFor();
  await doc(member).getByRole("link", { name: "次のページ" }).click();
  await heading(member, "移行した補遺");
  await checkDocumentLibrary(owner, member, origin, slug, project, imported, png);
  await checkWorkspaceLibrary(owner,member,origin,slug,project);
  assert.deepEqual(errors, []);
});
