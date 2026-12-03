import assert from "node:assert/strict";
import test from "node:test";
import { chromium } from "playwright-core";
import { editorTeam } from "./editor-team.mjs";
import { checkPages } from "./pages.mjs";

test("two project members edit and restore a formatted page using fresh SQLite and the real socket", async (t) => {
  const origin = process.env.PLANE_TEST_FRESH_URL;
  assert.ok(process.env.PLANE_TEST_SUITE === "pages" && origin);
  const browser = await chromium.launch({ channel: process.env.PLANE_TEST_BROWSER_CHANNEL });
  t.after(() => browser.close());
  const a = await browser.newContext({ locale: "ja-JP" }),
    b = await browser.newContext({ locale: "ja-JP" });
  const owner = await a.newPage(),
    member = await b.newPage(),
    errors = [];
  for (const page of [owner, member]) {
    page.setDefaultTimeout(9000);
    page.on("pageerror", (error) => errors.push(error.message));
  }
  const { slug, project } = await editorTeam(a, b, origin);
  try {
    await checkPages(owner, { slug, project }, origin, member, true);
  } catch (error) {
    if (process.env.PLANE_TEST_DIAGNOSTICS === "1") console.error({
      errors, body: await owner.locator(".document-body").first().innerText().catch(() => ""),
      controls: await owner.locator("[role=menu],.page-toolbox").allInnerTexts(),
      active: await owner.evaluate(() => document.activeElement?.outerHTML.slice(0, 320))
    });
    throw error;
  }
  assert.deepEqual(errors, []);
});
