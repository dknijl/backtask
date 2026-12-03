import {dropFiles} from "./file-drop.mjs";
/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import assert from "node:assert/strict";
import { mkdir, writeFile } from "node:fs/promises";
import { join } from "node:path";
import { test } from "node:test";
import { launchBrowser } from "./engines.mjs";

const roles = [
  { id: "owner", name: "ワークスペース管理者", workspace: 20, project: 20 },
  { id: "admin", name: "プロジェクト管理者", workspace: 15, project: 20 },
  { id: "member", name: "一般メンバー", workspace: 15, project: 15 },
  { id: "guest", name: "ワークスペースゲスト", workspace: 5, project: 5 },
  { id: "outsider", name: "プロジェクト非参加者", workspace: 15, project: 0 },
  { id: "team", name: "チーム経由のメンバー", workspace: 15, project: 15 },
];
const formats = [
  { id: "desktop", name: "PC", width: 1440, height: 900 },
  { id: "mobile", name: "スマートフォン", width: 390, height: 844 },
];
const slug = "production-team",
  projectName = "企画開発",
  ownerIssue = "リリース前のデザインを確認する";
const guestIssue = "ヘルプの掲載内容を見直す",
  wikiTitle = "リリース手順",
  fileName = "確認事項.txt";
const bytes = Buffer.from("リリース前にヘルプと管理権限を確認します。\n");
const base = "/api/workspaces/" + slug + "/";
const publicWikiText = "公開担当者が運用手順とチェック項目を確認します。";
const secret = "非公開の承認記録",
  file = { name: fileName, mimeType: "text/plain", buffer: bytes };

function result(response, status, name) {
  assert.equal(response.status(), status, name + " returned " + response.status());
  return response;
}

async function actor(browser, origin, role) {
  const context = await browser.newContext({
    locale: "ja-JP",
    timezoneId: "Asia/Tokyo",
    viewport: { width: 1440, height: 900 },
  });
  const page = await context.newPage(),
    request = context.request,
    errors = [];
  page.setDefaultTimeout(6000);
  page.on("pageerror", (err) => errors.push(err.message));
  const get = (path) => request.get(origin + path, { headers: { Accept: "application/json" } });
  async function write(method, path, data, options = {}) {
    const csrf = (
      await (await get(path.includes("/admins/") ? "/api/instances/admins/csrf/" : "/auth/get-csrf-token/")).json()
    ).csrf_token;
    const payload = options.form
      ? { form: { ...data, csrfmiddlewaretoken: csrf } }
      : options.multipart
        ? { multipart: data }
        : { data };
    const response = await request.fetch(origin + path, {
      method,
      ...payload,
      maxRedirects: 0,
      headers: { Origin: origin, Accept: "application/json", "X-CSRFToken": csrf },
    });
    return result(response, options.status ?? 200, role.id + " " + method + " " + path);
  }
  const email = role.id + "@example.test",
    credentials = { email, password: "Roles-Fixture-Password31!" };
  if (role.id === "owner") {
    await write(
      "POST",
      "/api/instances/admins/sign-up/",
      { ...credentials, first_name: "佐藤", company_name: "企画制作" },
      { form: true, status: 302 }
    );
  }
  await write("POST", role.id === "owner" ? "/auth/sign-in/" : "/auth/sign-up/", credentials, {
    form: true,
    status: 302,
  });
  const { user } = await (await get("/api/users/session/")).json();
  assert.equal(user.email, email);
  return { ...role, context, user, email, get, write, page, errors };
}

async function buildFixture(people) {
  const [owner, admin, member, guest, outsider, team] = people;
  await owner.write("POST", "/api/workspaces/", { slug, name: "プロダクト制作" }, { status: 201 });
  for (const person of [admin, member, guest, outsider, team]) {
    // Let this later restricted guest create a work item under their own identity first.
    await owner.write("POST", base + "members/", { email: person.email, role: 15 }, { status: 201 });
  }
  const project = await (
    await owner.write(
      "POST",
      base + "projects/",
      {
        name: projectName,
        identifier: "PLAN",
        network: 0,
        guest_view_all_features: false,
        page_view: true,
      },
      { status: 201 }
    )
  ).json();
  const api = base + "projects/" + project.id + "/",
    url = "/" + slug + "/projects/" + project.id + "/";
  const settings = "/" + slug + "/settings/projects/" + project.id + "/";
  await owner.write(
    "POST",
    api + "members/",
    { members: [admin, member, guest].map((p) => ({ member_id: p.user.id, role: p.id === "admin" ? 20 : 15 })) },
    { status: 201 }
  );
  await owner.write(
    "POST",
    api + "issues/",
    { name: ownerIssue, priority: "high", assignee_ids: [admin.user.id] },
    { status: 201 }
  );
  const own = await (
    await guest.write("POST", api + "issues/", { name: guestIssue, priority: "medium" }, { status: 201 })
  ).json();
  const wsMember = (await (await owner.get(base + "members/")).json()).find((p) => p.member.id === guest.user.id);
  await owner.write("PATCH", base + "members/" + wsMember.id + "/", { role: 5 });
  const selection = {
    name: "ヘルプ編集",
    description: "公開手順の校閲を担当",
    members: [team.user.id],
    projects: [project.id],
  };
  const grant = await (await owner.write("POST", base + "backtask-teams/", selection, { status: 201 })).json();
  const wiki = await (
    await owner.write("POST", api + "wiki/", { title: wikiTitle, body: publicWikiText }, { status: 201 })
  ).json();
  const privateWiki = await (
    await owner.write(
      "POST",
      api + "wiki/",
      { title: secret, body: "承認者のみ", visibility: "private" },
      { status: 201 }
    )
  ).json();
  const asset = await (
    await owner.write(
      "POST",
      api + "wiki/" + privateWiki.id + "/attachments/",
      { file },
      { multipart: true, status: 201 }
    )
  ).json();
  const shared = await (
    await owner.write("POST", api + "shared-files/", { kind: "file", file }, { multipart: true, status: 201 })
  ).json();
  return {
    project,
    url,
    api,
    settings,
    grant,
    wiki,
    privateWiki,
    privateAsset: asset.url,
    sharedUrl: api + "shared-files/" + shared.id + "/content/?download=1",
    own,
  };
}

function screenshotBook(output) {
  const shots = [];
  return {
    async take(person, format, title, page = person.page) {
      if (!output) return;
      const name = person.id + "-" + format.id + "-" + (shots.length + 1) + ".png";
      await page.evaluate(() => document.fonts.ready);
      await page.screenshot({ path: join(output, name), animations: "disabled" });
      shots.push({ role: person.name, format: format.name, title, name });
    },
    async finish() {
      if (!output) return;
      const sections = [...new Set(shots.map((s) => s.role))].map(
        (role, i) =>
          `<section id="role-${i}"><h2>${role}</h2>${formats
            .map(
              (format) =>
                `<h3>${format.name}</h3><div>${shots
                  .filter((s) => s.role === role && s.format === format.name)
                  .map(
                    (s) =>
                      `<figure><a href="${s.name}"><img loading="lazy" src="${s.name}" alt="${s.title}"></a><figcaption>${s.title}</figcaption></figure>`
                  )
                  .join("")}</div>`
            )
            .join("")}</section>`
      );
      const nav = [...new Set(shots.map((s) => s.role))].map((r, i) => `<a href="#role-${i}">${r}</a>`).join(" ");
      await writeFile(
        join(output, "index.html"),
        `<!doctype html><html lang="ja"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Backtaskの役割別画面</title><style>body{max-width:1450px;margin:auto;padding:22px;font:15px system-ui,sans-serif;color:#25324b;background:#fbfcff}nav{display:flex;gap:12px;flex-wrap:wrap}h2{margin:38px 0 6px;border-top:1px solid #ccd6e3;padding-top:20px}section>div{display:flex;gap:14px;flex-wrap:wrap}figure{margin:0;max-width:min(100%,326px)}img{width:auto;max-width:100%;height:180px;object-fit:contain;object-position:left top;display:block}figcaption{margin:6px 0 10px}a{color:#234dac}</style><h1>Backtaskの役割別画面</h1><p>専用SQLiteで同じ私有プロジェクトに接続したChromeの画面。画像を選ぶと原寸で開きます。</p><nav>${nav}</nav>${sections.join("")}</html>`
      );
    },
  };
}

test("private Backtask project permissions across six independent sessions and last team removal", async (t) => {
  const origin = process.env.PLANE_TEST_FRESH_URL,
    output = process.env.PLANE_TEST_ROLE_GALLERY;
  assert.ok(process.env.PLANE_TEST_SUITE === "roles" && origin);
  if (output) await mkdir(output, { recursive: true });
  const browser = await launchBrowser();
  t.after(() => browser.close());
  const people = [];
  for (const role of roles) people.push(await actor(browser, origin, role));
  const [owner, , , , , team] = people,
    f = await buildFixture(people),
    book = screenshotBook(output);
  let savedBody = publicWikiText;
  const wikiPath = "wiki/" + f.wiki.id + "/",
    privatePath = "wiki/" + f.privateWiki.id + "/";
  async function visit(person, path, status = 200) {
    const response = result(await person.page.goto(origin + path), status, person.id + " UI " + path);
    if (status >= 400) {
      await person.page.locator("h1").first().waitFor();
      assert.ok(!(await person.page.locator("body").innerText()).includes(secret));
    }
    return response;
  }
  async function checkAccess(person) {
    const member = !!person.project,
      writer = person.project >= 15;
    const list = await person.get(f.api + "issues/");
    result(list, member ? 200 : 403, person.id + " issue list");
    if (member) {
      const names = (await list.json()).results.map((row) => row.name);
      assert.ok(names.includes(guestIssue));
      assert.equal(names.includes(ownerIssue), writer);
    }
    const directory = await (await person.get(base + "projects/")).json();
    assert.equal(
      directory.some((p) => p.id === f.project.id),
      member,
      person.id + " private project discovery"
    );
    result(await person.get(f.api + wikiPath), member ? 200 : 403, person.id + " Wiki");
    result(
      await person.get(f.api + privatePath),
      person.id === "owner" ? 200 : member ? 404 : 403,
      person.id + " private Wiki"
    );
    const bytesResponse = await person.get(f.privateAsset);
    result(bytesResponse, person.id === "owner" ? 200 : member ? 404 : 403, person.id + " private file");
    if (person.id === "owner") assert.deepEqual(await bytesResponse.body(), bytes);
    const shared = await person.get(f.sharedUrl);
    result(shared, member ? 200 : 403, person.id + " shared file");
    if (member) assert.deepEqual(await shared.body(), bytes);
    if (!writer) {
      await person.write("POST", f.api + "issues/", { name: "権限のない追加" }, { status: 403 });
      await person.write("PATCH", f.api + wikiPath, { base_version: 1, body: "権限のない追記" }, { status: 403 });
      await person.write("POST", f.api + "shared-files/", { kind: "file", file }, { multipart: true, status: 403 });
    }
    const hooks = await person.get(f.api + "backtask-integrations/webhooks/");
    result(hooks, person.project === 20 ? 200 : 403, person.id + " project administration");
    const ops = await person.get(base + "backtask-operations/announcements/");
    result(ops, 200, person.id + " workspace announcement list");
    result(
      await person.get(base + "backtask-operations/announcements/?manage=1"),
      person.workspace === 20 ? 200 : 403,
      person.id + " workspace administration"
    );
  }

  async function screen(person, format) {
    const page = person.page,
      member = !!person.project,
      writer = person.project >= 15,
      manager = person.project === 20;
    await page.setViewportSize({ width: format.width, height: format.height });
    if (member) {
      await visit(person, f.url + "issues/");
      await page.locator("tbody .issue-row-title a").filter({ hasText: guestIssue }).waitFor();
      assert.equal(
        await page.locator("tbody .issue-row-title a").filter({ hasText: ownerIssue }).count(),
        writer ? 1 : 0
      );
      assert.equal(await page.locator(".issue-primary.list-create").count(), writer ? 1 : 0);
      await book.take(person, format, "課題一覧");
      await visit(person, f.url + wikiPath);
      await page.locator("[data-wiki-body]").getByText(publicWikiText, { exact: false }).waitFor();
      const edit = page.locator(".wiki-actions").getByRole("button", { name: "編集", exact: true });
      assert.equal(await edit.count(), writer ? 1 : 0);
      assert.equal(await page.locator("input[name=wiki_attachment]").count(), writer ? 1 : 0);
      if (!writer && format.id === "desktop") {
        await dropFiles(page,page.locator(".wiki-attachments"),[{name:"denied.txt",mimeType:"text/plain",buffer:Buffer.from("denied")}],false);
        assert.equal(await page.locator(".wiki-file a[download=\"denied.txt\"]").count(),0);
      }
      await book.take(person, format, "プロジェクトWiki");
      if (writer && format.id === "desktop") {
        await edit.click();
        await page.locator("textarea[name=wiki_body]").waitFor();
        await book.take(person, format, "Wiki編集");
        if (person.id === "member") {
          savedBody = publicWikiText + "\n\n手順とチェック項目を校閲しました。";
          await page.locator("textarea[name=wiki_body]").fill(savedBody);
          await page.getByRole("button", { name: "保存", exact: true }).click();
          await page.locator("[data-wiki-body]").getByText("手順とチェック項目を校閲しました。").waitFor();
          assert.equal((await (await owner.get(f.api + wikiPath)).json()).body, savedBody);
        } else await page.getByRole("button", { name: "キャンセル", exact: true }).click();
      }
      await visit(person, f.url + "files/");
      const files = page.locator(".bt-files");
      await files.getByRole("button", { name: fileName }).waitFor();
      assert.equal(await files.getByRole("button", { name: "アップロード", exact: true }).count(), writer ? 1 : 0);
      if (person.id === "member" && format.id === "desktop") {
        const receipt = Buffer.from("一般メンバーが追加した確認記録");
        await dropFiles(page,files.locator(".rows"),[{name:"受取記録.txt",mimeType:"text/plain",buffer:receipt}]);
        const dialog = files.getByRole("dialog");
        const chooser=page.waitForEvent("filechooser");
        await dialog.locator("input[type=file]").press("Enter");
        await (await chooser).setFiles({ name: "校閲記録.txt", mimeType: "text/plain", buffer: receipt });
        await dialog.getByRole("button", { name: "アップロード", exact: true }).click();
        const upload = files.locator("article").filter({ hasText: "校閲記録.txt" });
        const href = await upload.getByRole("link", { name: "取得", exact: true }).getAttribute("href");
        assert.deepEqual(await (await owner.get(href)).body(), receipt);
        const dropped=files.locator("article").filter({hasText:"受取記録.txt"});
        const droppedUrl=await dropped.getByRole("link",{name:"取得",exact:true}).getAttribute("href");
        assert.deepEqual(await (await owner.get(droppedUrl)).body(),receipt);
      }
      if (!writer && format.id==="desktop") {
        await dropFiles(page,files.locator(".rows"),[{name:"denied.txt",mimeType:"text/plain",buffer:Buffer.from("denied")}],false);
        assert.equal(await files.getByRole("dialog").count(),0);
      }
      await book.take(person, format, "共有ファイル");
      await visit(person, f.settings);
      const integrations = page.locator(`a[href="${f.settings}integrations/"]`);
      await page.locator(".member-content[data-screen=project-settings]").waitFor();
      assert.equal(await integrations.count(), manager ? 1 : 0, person.id + " project admin link");
      if (manager) {
        await visit(person, f.settings + "integrations/");
        await page.locator(".bt-integrations h1").waitFor();
      } else await visit(person, f.settings + "integrations/", 403);
      await book.take(person, format, manager ? "プロジェクト管理" : "管理画面のアクセス拒否");
      await visit(person, f.url + privatePath, person.id === "owner" ? 200 : 404);
      if (person.id === "owner") await page.locator("[data-wiki-body]").getByText("承認者のみ").waitFor();
    } else {
      await visit(person, "/" + slug + "/projects/");
      await page.locator(".member-content[data-screen=projects] .project-grid").waitFor({ state: "attached" });
      assert.ok(!(await page.locator("main").innerText()).includes(projectName));
      await book.take(person, format, "プロジェクト一覧");
      for (const path of ["issues/", wikiPath, "files/"]) await visit(person, f.url + path, 403);
      await book.take(person, format, "私有プロジェクトのアクセス拒否");
    }
    await visit(person, "/" + slug + "/");
    await page.locator(".backtask-nav").waitFor({ state: "attached" });
    const opPath = "/" + slug + "/settings/operations/";
    assert.equal(
      await page.locator(`.backtask-nav a[href="${opPath}"]`).count(),
      person.workspace === 20 ? 1 : 0,
      person.id + " workspace admin link"
    );
    await visit(person, opPath, person.workspace === 20 ? 200 : 403);
    if (person.workspace === 20) {
      await page.locator(".bt-ops h1").waitFor();
      await book.take(person, format, "ワークスペース運用管理");
    }
    assert.deepEqual(person.errors, []);
  }
  for (const person of people) {
    await checkAccess(person);
    for (const format of formats) await screen(person, format);
  }
  // Keep the team-only member's current document and cookie open through the removal.
  await visit(team, f.url + wikiPath);
  await team.page.locator(".wiki-actions").getByRole("button", { name: "編集", exact: true }).click();
  const draft = team.page.locator("textarea[name=wiki_body]");
  await draft.fill("チーム権限解除と同時の編集");
  await owner.write("DELETE", base + "backtask-teams/" + f.grant.id + "/", undefined, { status: 204 });
  const denied = team.page.waitForResponse((res) => res.request().method() === "PATCH" && res.url().includes(wikiPath));
  await team.page.getByRole("button", { name: "保存", exact: true }).click();
  result(await denied, 403, "same session after revocation");
  await team.page.getByRole("alert").filter({ hasText: "このページにアクセスする権限がありません。" }).waitFor();
  assert.ok(
    await team.page.getByRole("button", { name: "保存", exact: true }).isDisabled(),
    "revoked editor offers save"
  );
  assert.equal(await draft.inputValue(), "チーム権限解除と同時の編集");
  const draftKey = "backtask.wiki." + team.user.id + "." + f.api + "wiki/." + f.wiki.id;
  assert.equal(
    await team.page.evaluate((key) => JSON.parse(localStorage.getItem(key))?.body, draftKey),
    "チーム権限解除と同時の編集"
  );
  assert.equal((await (await owner.get(f.api + wikiPath)).json()).body, savedBody);
  assert.equal((await (await team.get("/api/users/session/")).json()).user.id, team.user.id);
  const revoked = { ...team, id: "revoked", name: "最後のチーム権限を解除した直後", project: 0 };
  for (const format of formats) {
    await team.page.setViewportSize({ width: format.width, height: format.height });
    await team.page.getByRole("alert").scrollIntoViewIfNeeded();
    await book.take(revoked, format, "編集権限の失効と下書きの保持");
  }
  // Reloading a dirty editor invokes the normal browser leave confirmation.
  team.page.on("dialog", (dialog) => dialog.accept());
  await checkAccess(revoked);
  for (const format of formats) await screen(revoked, format);
  await book.finish();
});
