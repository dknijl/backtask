import assert from "node:assert/strict";

export async function checkPublication(browser, member, { slug, project }, origin, collaborator) {
  await member.goto(origin + "/" + slug + "/settings/projects/" + project.id + "/");
  const entry = member.getByRole("main");
  await entry.getByText("プロジェクトを公開", { exact: true }).click();
  const toggle = entry.getByRole("switch", { name: "公開", exact: true });
  assert.equal(await toggle.getAttribute("aria-checked"), "false");
  await toggle.click();
  const anchorPath = await entry.getByRole("link", { name: "プレビュー" }).getAttribute("href");
  const publicUrl = new URL(anchorPath, origin).href;
  const crawler = await browser.newContext({ javaScriptEnabled: false });
  const visitor = await browser.newContext();
  try {
    const staticPage = await crawler.newPage();
    await staticPage.goto(publicUrl);
    assert.equal(await staticPage.locator('meta[property="og:title"]').getAttribute("content"), project.name);
    assert.ok((await staticPage.locator("#plane-public-preview li").count()) > 0);
    const page = await visitor.newPage();
    await page.goto(publicUrl);
    await page.locator("#plane-app h1").waitFor();
    await page.locator("#plane-public-preview").waitFor({ state: "detached" });
    assert.equal(await page.locator("#plane-app h1").textContent(), project.name);
    await page.getByRole("link", { name: "Kanban", exact: true }).click();
    await page.locator(".space-groups.kanban").waitFor();
    await page.locator(".space-filter summary").click();
    await page.locator('.space-popover a[href*="priority=urgent"]').click();
    await page.waitForURL((url) => url.searchParams.get("priority") === "urgent");
    const clear = page.locator(".space-active-filters a").last();
    await clear.waitFor({timeout:8000}).catch(async error => {
      throw new Error("Missing active public filter at "+page.url()+" after selecting urgent; document: "+(await page.locator("body").innerText()).slice(0,350), {cause:error});
    });
    await clear.click();
    await page.waitForURL((url) => !url.searchParams.has("priority") && url.searchParams.get("board") === "kanban");
    await page.locator(".space-filter summary").click();
    await page.locator('.space-popover a[href*="states="]').first().click();
    await page.locator(".space-active-filters div a").first().click();
    await page.waitForURL((url) => !url.searchParams.has("states"));
    await page.goto(publicUrl);
    await page.getByRole("button", { name: "Switch to dark theme" }).click();
    assert.equal(await page.locator("html").getAttribute("data-theme"), "dark");
    await page.setViewportSize({ width: 390, height: 844 });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth), 390);
    await page.getByRole("button", { name: "Switch to light theme" }).click();
    await page.setViewportSize({ width: 1280, height: 720 });
    await page.locator("#plane-app li a").first().click();
    await page.locator("h2").waitFor();
    assert.ok(new URL(page.url()).searchParams.has("peekId"));
    await page.locator("dialog[open] select").selectOption("modal");
    await page.keyboard.press("Escape");
    await page.locator("#plane-app li a").first().click();
    await page.locator("dialog[open] h2").waitFor();
    assert.equal(await page.locator("form:has([name=comment])").count(), 0);
    async function toggleFeature(key) {
      const result = member.waitForResponse(
        (r) => r.request().method() === "PATCH" && r.url().includes("/project-deploy-boards/")
      );
      await entry.locator('[data-board-feature="' + key + '"]').click();
      assert.equal((await result).status(), 200);
    }
    await toggleFeature("is_comments_enabled");
    await toggleFeature("is_votes_enabled");
    await toggleFeature("is_reactions_enabled");
    await page.reload();
    await page.getByRole("link", { name: "ログイン", exact: true }).waitFor();
    assert.equal(await page.locator("form:has([name=comment])").count(), 0);
    const publicPeek = page.url();
    const actor = await browser.newContext();
    try {
      const writer = await actor.newPage();
      await writer.goto(origin + "/spaces/");
      await writer.locator("[name=email]").fill(collaborator.email);
      await writer.locator("form button").click();
      await writer.locator("[name=password]").fill(collaborator.password);
      await writer.locator("button[type=submit]").click();
      await writer
        .locator("summary")
        .filter({ has: writer.locator("span") })
        .waitFor();
      assert.equal(await writer.locator(".space-account summary").getAttribute("aria-label"), collaborator.email);
      await writer.goto(publicPeek);
      const positive = writer.locator("section:has(> h3) button[aria-pressed]").first();
      const reaction = writer.getByRole("button", { name: /👍/u });
      const upvoted = writer.waitForResponse((r) => r.request().method() === "POST" && r.url().endsWith("/votes/"));
      await positive.click();
      assert.equal((await upvoted).status(), 201);
      const reacted = writer.waitForResponse((r) => r.request().method() === "POST" && r.url().endsWith("/reactions/"));
      await writer.locator(".reaction-add").click();
      await writer.locator(".reaction-search input").fill("いいね");
      await writer.locator(".reaction-search select").selectOption("5");
      await writer.locator(".reaction-picker button").filter({ hasText: "👍" }).first().click();
      const saved = await reacted;
      assert.equal(saved.status(), 201);
      assert.equal((await saved.json()).reaction, "128077-127999");
      const discussion = writer.locator("form:has([name=comment])");
      const text = "外部の参加者による公開コメント";
      await discussion.locator("[contenteditable=true]").fill(text);
      const png = Buffer.from(
        "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jQZkAAAAASUVORK5CYII=",
        "base64"
      );
      await discussion
        .locator('input[type="file"]')
        .setInputFiles({ name: "public-feedback.png", mimeType: "image/png", buffer: png });
      await discussion.locator("[contenteditable=true] img[src]").waitFor();
      await discussion.getByRole("button", { name: "Markdown", exact: true }).click();
      const source = discussion.locator("[name=comment_markdown]");
      const withImage = await source.inputValue();
      assert.ok(withImage.includes("public-feedback.png"));
      await source.fill(withImage + "\n\n```javascript\nconst release = 4;\n```");
      await discussion.getByRole("button", { name: "プレビュー", exact: true }).click();
      await discussion.locator(".issue-markdown-preview pre.plane-highlighted-code").waitFor();
      await discussion.locator("button[type=submit]").click();
      await writer.locator("article").filter({ hasText: text }).waitFor();
      await page.reload();
      await page.locator("article").filter({ hasText: text }).waitFor();
      await page.locator("article").filter({hasText:text}).locator("pre.plane-highlighted-code code.language-javascript").waitFor();
      const img = page.locator("article").filter({ hasText: text }).locator("img");
      await img.waitFor();
      await page.waitForFunction(() => document.querySelector("article img")?.naturalWidth === 1);
      const assetUrl = new URL(await img.getAttribute("src"), origin).href;
      assert.ok((await (await visitor.request.get(assetUrl)).body()).equals(png));
      assert.equal(await page.locator("article button").count(), 0);
      const host = await actor.newPage();
      await host.goto(origin + "/spaces/");
      await host.evaluate((url) => {
        const frame = document.createElement("iframe");
        frame.src = url;
        frame.width = "1000";
        frame.height = "800";
        document.body.replaceChildren(frame);
      }, publicPeek);
      const embedded = host.frameLocator("iframe");
      await embedded.locator("article").filter({ hasText: text }).waitFor();
      assert.equal(
        await embedded.locator(".reaction-add, .space-account, form:has([name=comment]), article button").count(),
        0
      );
      await host.close();
      assert.ok(!(await page.locator("main").innerText()).includes("確認しました <設計>"));
      await writer.reload();
      assert.equal(await positive.getAttribute("aria-pressed"), "true");
      assert.equal(await reaction.getAttribute("aria-pressed"), "true");
      const removedVote = writer.waitForResponse(
        (r) => r.request().method() === "DELETE" && r.url().endsWith("/votes/")
      );
      await positive.click();
      assert.equal((await removedVote).status(), 204);
      const removedReaction = writer.waitForResponse(
        (r) => r.request().method() === "DELETE" && r.url().includes("/reactions/")
      );
      await reaction.click();
      assert.equal((await removedReaction).status(), 204);
      await toggleFeature("is_votes_enabled");
      await toggleFeature("is_reactions_enabled");
      await toggleFeature("is_comments_enabled");
      await writer.reload();
      await writer.locator("main h2").waitFor();
      assert.equal(await writer.locator("form:has([name=comment])").count(), 0);
      assert.equal(await positive.count(), 0);
    } finally {
      await actor.close();
    }
    await toggle.click();
    await entry.getByRole("link", { name: "プレビュー" }).waitFor({ state: "detached" });
    assert.equal((await page.reload()).status(), 404);
    assert.equal((await staticPage.reload()).status(), 404);
  } finally {
    await crawler.close();
    await visitor.close();
  }
}
