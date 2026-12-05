import assert from "node:assert/strict";
import test from "node:test";
import { mkdir } from "node:fs/promises";
import { join } from "node:path";
import { setTimeout as delay } from "node:timers/promises";
import { launchBrowser } from "./engines.mjs";
import { editorTeam } from "./editor-team.mjs";
import { openIssueForm } from "./issue-form.mjs";
import { dropFiles } from "./file-drop.mjs";
import { checkDocumentPreviews, checkDocumentSearch, checkRevokedDocuments } from "./document-search.mjs";

function luminance(color) {
  const [r, g, b] = color
    .match(/[\d.]+/g)
    .map(Number)
    .map((byte) => {
      const channel = byte / 255;
      return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
    });
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}
async function palette(block) {
  const result = await block.evaluate((el) => ({
    bg: getComputedStyle(el).backgroundColor,
    colors: [
      ...new Set(
        [...el.querySelectorAll("code > span")]
          .filter((e) => e.textContent.trim())
          .map((e) => getComputedStyle(e).color)
      ),
    ],
  }));
  assert.ok(result.colors.length >= 3, JSON.stringify(result));
  const bg = luminance(result.bg);
  for (const color of result.colors) {
    const fg = luminance(color);
    assert.ok((Math.max(fg, bg) + 0.05) / (Math.min(fg, bg) + 0.05) >= 4.5, color + " against " + result.bg);
  }
  return result;
}

test("Reading and editing code follows system colors, and attachment search follows live project access", async (t) => {
  const origin = process.env.PLANE_TEST_FRESH_URL;
  assert.ok(origin);
  const browser = await launchBrowser();
  t.after(() => browser.close());
  const admin = await browser.newContext({ locale: "ja-JP", colorScheme: "light" });
  const reader = await browser.newContext({ locale: "ja-JP" });
  const { slug, project, person, base } = await editorTeam(admin, reader, origin);
  const api = origin + base + "projects/" + project.id + "/";
  const page = await admin.newPage(),
    member = await reader.newPage();
  const { csrf_token } = await (await admin.request.get(origin + "/auth/get-csrf-token/")).json();
  const headers = { Origin: origin, "X-CSRF-TOKEN": csrf_token };
  const source = 'const label = "<button>確認</button>";\nconsole.log(label);';
  const created = await admin.request.post(api + "issues/", {
    headers,
    data: {
      name: "添付資料の確認",
      description_html:
        '<pre><code class="language-js">' + source.replaceAll("<", "&lt;").replaceAll(">", "&gt;") + "</code></pre>",
    },
  });
  assert.equal(created.status(), 201);
  const issue = await created.json(),
    detail = origin + "/" + slug + "/browse/" + project.identifier + "-" + issue.sequence_id + "/";
  await page.goto(detail);
  const block = page.locator(".issue-description pre.plane-highlighted-code");
  const palettes = [];
  for (const mode of ["light", "dark"]) {
    await page.emulateMedia({ colorScheme: mode });
    await page.reload();
    await block.locator("code > span").first().waitFor();
    assert.equal(await block.textContent(), source);
    assert.equal(await block.locator("button").count(), 0);
    palettes.push(await palette(block));
    if (process.env.PLANE_TEST_SCREENSHOT_DIR) {
      await mkdir(process.env.PLANE_TEST_SCREENSHOT_DIR, { recursive: true });
      await block.screenshot({ path: join(process.env.PLANE_TEST_SCREENSHOT_DIR, "code-" + mode + ".png") });
    }
  }
  assert.notDeepEqual(palettes[0], palettes[1]);
  const edit = await openIssueForm(page, true);
  await edit.locator(".ProseMirror pre.plane-highlighted-code .plane-code-token").first().waitFor();
  assert.equal(await edit.locator(".ProseMirror pre").textContent(), source);
  await page.keyboard.press("Escape");
  const needle = "照合伝票XQ39",
    filename = "納品一覧.txt",
    contents = "議事録 " + needle + " 検収済み";
  const box = page.locator(".issue-attachments");
  await dropFiles(page, box, [{ name: filename, mimeType: "text/plain", buffer: Buffer.from(contents) }]);
  await box.locator("button[type=submit]").click();
  const file = box.getByRole("link", { name: filename, exact: true });
  await file.waitFor();
  const fileUrl = new URL(await file.getAttribute("href"), origin).href;
  const query = origin + base + "search/?search=" + encodeURIComponent(needle);
  let found;
  for (let attempt = 0; attempt < 60; attempt++) {
    const response = await reader.request.get(query);
    assert.ok(response.ok(), (await response.text()).slice(0, 300));
    found = (await response.json()).results.file.find((row) => row.name === filename);
    if (found) break;
    await delay(250);
  }
  assert.ok(found, "file is indexed by its contents after upload");
  assert.equal(found.source, "issue");
  const library = origin + "/" + slug + "/backtask/search/?kind=file&q=" + encodeURIComponent(needle);
  await member.goto(library);
  const row = member.locator(".library-results li[data-kind=file]");
  await row.getByRole("link", { name: filename }).waitFor();
  assert.equal(await row.locator("p mark").innerText(), needle);
  assert.equal(await member.locator(".library-count strong").innerText(), "1");
  await member.keyboard.press("Control+k");
  const command = member.locator("dialog.command-dialog");
  await command.getByRole("searchbox").fill(needle);
  const hit = command.getByRole("link", { name: new RegExp(filename) });
  await hit.waitFor();
  assert.ok((await hit.innerText()).includes(needle));
  await hit.click();
  await member.locator(".issue-attachments").getByRole("link", { name: filename, exact: true }).waitFor();

  const wiki = await admin.request.post(api + "wiki/", {
    headers,
    data: {
      title: "実装メモ",
      body: ["```php", "<?php echo '確認';", "```", "", "```diagram-private", "<tag>", "```"].join("\n"),
    },
  });
  assert.equal(wiki.status(), 201);
  const wikiPage = await wiki.json();
  await page.goto(origin + "/" + slug + "/projects/" + project.id + "/wiki/" + wikiPage.id + "/");
  const prose = page.locator("[data-wiki-body]");
  await prose.locator("pre.plane-highlighted-code code.language-php span").first().waitFor();
  assert.equal(await prose.locator("code.language-diagram-private").textContent(), "<tag>\n");
  assert.equal(await prose.locator("code.language-diagram-private span").count(), 0);

  const documents = process.env.PLANE_TEST_DOCUMENT_FIXTURES
    ? await checkDocumentSearch(
        process.env.PLANE_TEST_DOCUMENT_FIXTURES,
        admin,
        reader,
        origin,
        base,
        project.id,
        issue.id,
        headers
      )
    : [];
  if (documents.length) {
    const word = documents.find(file => file.name.endsWith(".docx"));
    await member.goto(origin + "/" + slug + "/backtask/search/?q=" + encodeURIComponent("サブスク"));
    const match = member.locator(".library-results li[data-kind=file]").filter({ hasText: word.name });
    await match.getByText("サブスク", { exact: true }).waitFor();
  }
  if (process.env.PLANE_TEST_OFFICE_PREVIEW === "1") await checkDocumentPreviews(member, origin, slug, documents);
  const list = await (await admin.request.get(api + "members/")).json();
  const membership = list.find((row) => row.member.id === person.id);
  assert.equal((await admin.request.delete(api + "members/" + membership.id + "/", { headers })).status(), 204);
  await checkRevokedDocuments(reader, documents);
  assert.equal((await reader.request.get(fileUrl)).status(), 403);
  await member.goto(library);
  await member.locator(".library-count strong").waitFor();
  assert.equal(await member.locator(".library-count strong").innerText(), "0");
  assert.equal(await row.count(), 0);
  const restricted = await reader.request.get(query);
  assert.deepEqual((await restricted.json()).results.file, []);
  assert.ok(!(await restricted.text()).includes(filename));
  assert.deepEqual(await (await admin.request.get(fileUrl)).body(), Buffer.from(contents));
});
