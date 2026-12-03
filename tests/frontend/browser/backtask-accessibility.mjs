import assert from "node:assert/strict";

export async function checkIssueAccessibility(page, engine, projectUrl) {
  await page.goto(projectUrl + "issues/");
  const search = page.getByRole("searchbox").last();
  const table = page.locator(".issue-table");
  await table.locator("tbody .issue-row-title a").first().waitFor();
  assert.match(await page.getByRole("search").ariaSnapshot(), /searchbox/);
  assert.match(await table.ariaSnapshot(), /link "DESIGN-\d+/);
  if (engine === "chromium") {
    const session = await page.context().newCDPSession(page);
    try {
      await search.focus();
      const before = page.url();
      await session.send("Input.imeSetComposition", { text: "でざいん", selectionStart: 4, selectionEnd: 4 });
      assert.equal(page.url(), before);
      await session.send("Input.insertText", { text: "デザイン" });
      assert.equal(await search.inputValue(), "デザイン");
      await search.press("Enter");
      await page.waitForURL((url) => url.searchParams.get("q") === "デザイン");
      await table.locator("tbody .issue-row-title a").first().waitFor();
    } finally {
      await session.detach();
    }
  }
  for (const width of [1440, 390]) {
    await page.setViewportSize({ width, height: 950 });
    await page.goto(projectUrl + "issues/");
    await table.locator("tbody .issue-row-title a").first().waitFor();
    // Increase rendered text independently of images, SVGs and viewport dimensions.
    await page.evaluate(() => {
      const text = [...document.querySelectorAll("body *")].filter((element) =>
        element instanceof HTMLElement && element.offsetWidth &&
        (element.matches("input,select,textarea") ||
         [...element.childNodes].some((node) => node.nodeType === Node.TEXT_NODE && node.textContent.trim())));
      const sizes = text.map((node) => parseFloat(getComputedStyle(node).fontSize));
      text.forEach((node, i) => node.style.setProperty("font-size", sizes[i] * 2 + "px", "important"));
    });
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), engine + " 200% text at " + width);
    const link = table.locator("tbody .issue-row-title a").first();
    await link.focus();
    assert.ok(await link.evaluate((element) => element === document.activeElement));
    await link.press("Enter");
    await page.locator(".issue-detail").waitFor();
  }
}
