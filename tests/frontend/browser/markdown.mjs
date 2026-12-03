/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import assert from "node:assert/strict";
import { dropFiles } from "./file-drop.mjs";
import test from "node:test";
import { mkdir } from "node:fs/promises";
import { join } from "node:path";
import { editorTeam } from "./editor-team.mjs";
import { launchBrowser } from "./engines.mjs";
import { openIssueForm } from "./issue-form.mjs";
import { checkIntake } from "./intake.mjs";

const source = [
  "## 設計メモ",
  "",
  "- **確認項目**",
  "",
  "```typescript",
  "const 件数 = 12;",
  "```",
  "",
  "<script>invalid markup</script>",
].join("\n");
const savedCode = (page, html) =>
  page.evaluate(
    (value) =>
      new DOMParser().parseFromString(value, "text/html").querySelector("pre > code.language-typescript")?.textContent,
    html
  );
async function markdown(editor, field, text) {
  await editor.getByRole("button", { name: "Markdown", exact: true }).click();
  const input = editor.locator("textarea[name=" + field + "_markdown]");
  await input.waitFor();
  if (text !== undefined) await input.fill(text);
  return input;
}
async function preview(editor) {
  await editor.getByRole("button", { name: "プレビュー", exact: true }).click();
  const area = editor.locator(".issue-markdown-preview");
  await area.locator("h2").getByText("設計メモ").waitFor();
  await area.locator("pre.plane-highlighted-code > code.language-typescript span").first().waitFor();
  assert.equal(await area.locator("script").count(), 0);
  assert.match(await area.innerText(), /<script>invalid markup<\/script>/);
}

test("Markdown editor previews and persists work item descriptions and comments in both workspace modes", async (t) => {
  const origin = process.env.PLANE_TEST_FRESH_URL;
  assert.ok(origin && process.env.PLANE_TEST_SUITE === "markdown");
  const browser = await launchBrowser();
  t.after(() => browser.close());
  const admin = await browser.newContext({ locale: "ja-JP" }),
    other = await browser.newContext({ locale: "ja-JP" });
  const { slug, base, project } = await editorTeam(admin, other, origin),
    root = origin + "/" + slug + "/projects/" + project.id + "/";
  const api = origin + base + "projects/" + project.id + "/issues/",
    page = await admin.newPage(),
    member = await other.newPage();
  const errors = [];
  for (const tab of [page, member]) {
    tab.setDefaultTimeout(9000);
    tab.on("pageerror", (e) => errors.push(e.message));
  }
  for (const enabled of [true, false]) {
    if (!enabled) {
      const { csrf_token } = await (await admin.request.get(origin + "/auth/get-csrf-token/")).json();
      const update = await admin.request.patch(origin + base + "backtask-mode/", {
        data: { enabled },
        headers: { Origin: origin, "X-CSRFToken": csrf_token },
      });
      assert.equal((await update.json()).enabled, false);
    }
    const title = "設計レビュー " + (enabled ? "Backtask" : "Plane");
    await page.goto(root + "issues/?create=1");
    const form = page.getByRole("dialog").locator("form.issue-editor");
    await form.locator("[name=name]").fill(title);
    await form.locator(".create-description button").first().click();
    const input = await markdown(form, "description", source);
    await preview(form);
    if (process.env.PLANE_TEST_SCREENSHOT_DIR) {
      await mkdir(process.env.PLANE_TEST_SCREENSHOT_DIR, { recursive: true });
      await page.getByRole("dialog").screenshot({
        path: join(process.env.PLANE_TEST_SCREENSHOT_DIR, (enabled ? "backtask" : "plane") + "-issue-markdown.png"),
      });
    }
    await markdown(form, "description");
    assert.equal(await input.inputValue(), source);
    const creating = page.waitForResponse((r) => r.url() === api && r.request().method() === "POST");
    await form.locator("button[type=submit]").click();
    const created = await creating;
    assert.equal(created.status(), 201);
    const item = await created.json();
    assert.equal(await savedCode(page, item.description_html), "const 件数 = 12;");
    const detail = origin + "/" + slug + "/browse/" + project.identifier + "-" + item.sequence_id + "/";
    await page.goto(detail);
    await page.locator(".issue-description pre > code.language-typescript").waitFor();
    const edit = await openIssueForm(page, true);
    const existing = await markdown(edit, "description");
    const reopened = await existing.inputValue();
    assert.match(reopened, /```typescript\nconst 件数 = 12;/);
    await existing.fill(reopened.replace("件数 = 12", "件数 = 18"));
    const saving = page.waitForResponse((r) => r.url() === api + item.id + "/" && r.request().method() === "PATCH");
    await edit.locator("button[type=submit]").click();
    assert.equal((await saving).status(), 204);
    await member.goto(detail);
    await member.locator(".issue-description pre code").getByText(/18/).first().waitFor();
    const composer = member.locator("form:has([name=comment])");
    const commentInput = await markdown(composer, "comment", source + "\n\n");
    const image = {
      name: "確認[画面]&copy;.png",
      mimeType: "image/png",
      buffer: Buffer.from(
        "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a+C8AAAAASUVORK5CYII=",
        "base64"
      ),
    };
    await dropFiles(member, commentInput, [image]);
    await member.waitForFunction(() =>
      document.querySelector('[name="comment_markdown"]')?.value.includes("/api/assets/")
    );
    await preview(composer);
    await composer.getByRole("img", { name: image.name, exact: true }).waitFor();
    const posting = member.waitForResponse((r) => r.url().endsWith("/comments/") && r.request().method() === "POST");
    await composer.locator("button[type=submit]").click();
    const reply = await posting;
    assert.equal(reply.status(), 201);
    const comment = await reply.json();
    await member.reload();
    const row = member.locator("#comment-" + comment.id);
    await row.locator("pre > code.language-typescript").waitFor();
    await row.getByRole("button", { name: "編集", exact: true }).click();
    const update = await markdown(row, "edit_comment");
    assert.match(await update.inputValue(), /```typescript/);
    await update.fill((await update.inputValue()).replace("件数 = 12", "件数 = 19"));
    const postingEdit = member.waitForResponse(
      (r) => r.url().endsWith("/comments/" + comment.id + "/") && r.request().method() === "PATCH"
    );
    await row.locator("button[type=submit]").click();
    assert.equal((await postingEdit).status(), 200);
    await page.reload();
    await page
      .locator("#comment-" + comment.id + " pre > code")
      .getByText(/19/)
      .first()
      .waitFor();
    const persisted = await (await admin.request.get(api + item.id + "/comments/")).json();
    const html = persisted.find((c) => c.id === comment.id).comment_html;
    assert.equal(await savedCode(page, html), "const 件数 = 19;");
    await page.locator("#comment-" + comment.id).getByRole("img", { name: image.name, exact: true }).waitFor();
    assert.doesNotMatch(html, /--code-light|<script>/);
  }
  const { csrf_token } = await (await admin.request.get(origin + "/auth/get-csrf-token/")).json();
  const rich = await admin.request.post(api, {
    headers: { Origin: origin, "X-CSRFToken": csrf_token },
    data: {
      name: "既存の書式を保持",
      description_html: '<p class="editor-paragraph-block" style="text-align: center;"><u>中央揃えの本文</u></p>',
    },
  });
  assert.equal(rich.status(), 201);
  const legacy = await rich.json();
  await page.goto(origin + "/" + slug + "/browse/" + project.identifier + "-" + legacy.sequence_id + "/");
  const legacyForm = await openIssueForm(page, true);
  await legacyForm.getByRole("button", { name: "Markdown", exact: true }).click();
  await legacyForm
    .getByRole("status")
    .getByText(/Markdownで表せない書式/)
    .waitFor();
  await legacyForm.locator("[name=description] u").getByText("中央揃えの本文").waitFor();
  await legacyForm.locator("[name=name]").fill("タイトルのみ変更");
  const legacySaved = page.waitForResponse(
    (r) => r.url() === api + legacy.id + "/" && r.request().method() === "PATCH"
  );
  await legacyForm.locator("button[type=submit]").click();
  assert.equal((await legacySaved).status(), 204);
  assert.equal(
    (await (await admin.request.get(api + legacy.id + "/")).json()).description_html,
    legacy.description_html
  );
  await checkIntake(page, { slug, project }, origin);
  const publication = await admin.request.post(origin + base + "projects/" + project.id + "/project-deploy-boards/", {
    data: { is_comments_enabled: true },
    headers: { Origin: origin, "X-CSRFToken": csrf_token },
  });
  assert.equal(publication.status(), 200);
  const board = await publication.json(),
    publicItem = origin + "/spaces/issues/" + board.anchor + "/?peekId=" + legacy.id;
  await member.goto(publicItem);
  const feedback = member.locator("form:has([name=comment])");
  await markdown(feedback, "comment", source);
  await preview(feedback);
  const posted = member.waitForResponse((r) => r.request().method() === "POST" && r.url().endsWith("/comments/"));
  await feedback.locator("button[type=submit]").click();
  assert.equal((await posted).status(), 201);
  const anonymous = await browser.newContext(),
    publicPage = await anonymous.newPage();
  await publicPage.goto(publicItem);
  const visible = publicPage.locator(".issue-comment-body");
  await visible.locator("pre.plane-highlighted-code code.language-typescript span").first().waitFor();
  assert.equal(await publicPage.locator("form:has([name=comment])").count(), 0);
  await anonymous.close();
  assert.deepEqual(errors, []);
});
