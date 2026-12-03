/* eslint-disable no-await-in-loop -- The browser navigates and edits one planning screen at a time. */
import assert from "node:assert/strict";

export async function checkPlanning(member, { slug, project }, issue, origin) {
  for (const kind of ["cycles", "modules"]) {
    const root = origin + "/" + slug + "/projects/" + project.id + "/" + kind + "/";
    await member.goto(root);
    const title = kind + " " + Date.now();
    const form = member.locator("form:has([name=name])");
    await member.locator(".collection-bar .project-primary").click();
    await form.locator("[name=name]").fill(title);
    if(kind==="cycles"){
      await form.locator("[name=start_date]").fill(new Date(Date.now()-86400000).toISOString().slice(0,10));
      await form.locator("[name=end_date]").fill(new Date(Date.now()+7*86400000).toISOString().slice(0,10));
    }
    await form.getByRole("button").click();
    await member.getByRole("link", { name: title, exact: true }).click();
    await member.getByRole("heading", { name: title, level: 1 }).waitFor();
    await member.locator(".collection-bar .project-primary").click();
    await form.locator("[name=description]").fill("チームの計画");
    await form.getByRole("button").click();
    await member.getByRole("button", { name: "課題を追加", exact: true }).click();
    const label = project.identifier + "-" + issue.sequence_id;
    const choose = member.getByRole("button").filter({ hasText: label + " ·" });
    await choose.click();
    const linked = member.locator('.compact-issue[data-issue="'+issue.id+'"] .issue-row-title a');
    await linked.waitFor();
    const groupUrl = member.url();
    await member.goto(root.replace(/(cycles|modules)\/$/, "issues"));
    const issueRow = member.locator('.compact-issue[data-issue="'+issue.id+'"]');
    await issueRow.locator(".row-chip").getByText(title, {exact:true}).waitFor({timeout:4000});
    await member.locator('.project-sub-link[aria-current="page"], a[href$="/issues/"][aria-current="page"]').first().waitFor({timeout:4000});
    await member.goto(groupUrl);
    await member.reload();
    assert.equal(await member.locator(".collection-description").innerText(), "チームの計画");
    await linked.waitFor();
    if(kind==="cycles"){
      const detail=member.url();
      await member.goto(root);
      const summary=member.locator(".cycle-summary");
      await summary.locator(".segments").waitFor();
      await summary.getByRole("img").waitFor();
      await summary.getByRole("button",{name:"担当者"}).click();
      await summary.locator(".stat b").last().waitFor();
      await member.goto(detail);
    }
    const row=member.locator('.compact-issue[data-issue="'+issue.id+'"]');
    await row.locator(".row-options>button").click();
    const remove = row.getByRole("button",{name:"削除",exact:true});
    const removed = member.waitForResponse((r) => r.request().method() === "DELETE");
    await remove.click();
    assert.ok((await removed).ok());
    await linked.waitFor({ state: "detached" });
  }
}
