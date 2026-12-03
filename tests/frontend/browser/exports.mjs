import assert from "node:assert/strict";
import { execFile } from "node:child_process";
import { mkdtemp, rm, writeFile } from "node:fs/promises";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { promisify } from "node:util";

const execute = promisify(execFile);

async function zipContents(path) {
  // PHP's bundled Phar reader independently opens the ZIP and the nested OOXML workbook.
  const source = [
    "$path=realpath($argv[1]);",
    "$archive=new PharData($path);",
    "$result=[];",
    "foreach(new RecursiveIteratorIterator($archive) as $file){",
    '$name=substr($file->getPathname(),strlen("phar://".$path."/"));',
    "$result[$name]=base64_encode($file->getContent());",
    "}",
    "echo json_encode($result,JSON_THROW_ON_ERROR);",
  ].join("\n");
  const { stdout } = await execute(process.env.PHP_BINARY || "php", ["-r", source, path]);
  return Object.fromEntries(
    Object.entries(JSON.parse(stdout)).map(([name, bytes]) => [name, Buffer.from(bytes, "base64")])
  );
}

async function projectRequest(tab, path, project) {
  const { csrf_token } = await (await tab.request.get(new URL("/auth/get-csrf-token/", path).href)).json();
  return tab.request.post(path, {
    headers: { "X-CSRF-TOKEN": csrf_token, Origin: new URL(path).origin },
    data: { project: [project], provider: "csv", multiple: false },
  });
}

export async function checkExcludedExport(member, { slug, project }, origin) {
  const url = origin + "/" + slug + "/settings/exports/";
  await member.goto(url);
  await member.locator("[data-export-open]").click();
  await member.locator("[data-export-selection] summary").click();
  await member.locator("[name=all_projects]").uncheck();
  assert.equal(await member.locator('[name=project][value="' + project.id + '"]').count(), 0);
  assert.equal(
    (await projectRequest(member, origin + "/api/workspaces/" + slug + "/export-issues/", project.id)).status(),
    403
  );
}

async function download(page, format, project, separate, root, expected) {
  await page.locator("[data-export-open]").click();
  const form = page.locator("dialog[open] form:has([name=provider])");
  await form.locator("[name=provider]").selectOption(format);
  await form.locator("[data-export-selection] summary").click();
  await form.locator("[name=all_projects]").setChecked(!project);
  if (project) await form.locator('[name=project][value="' + project.id + '"]').check();
  await form.locator("[data-export-selection] summary").click();
  if (!(await form.locator("[data-export-options]").evaluate((e) => e.open)))
    await form.locator("[data-export-options] summary").click();
  await form.locator("[name=multiple]").setChecked(separate);
  const created = page.waitForResponse((r) => r.request().method() === "POST" && r.url().endsWith("/export-issues/"));
  await form.getByRole("button", { name: "エクスポート", exact: true }).click();
  const response = await created;
  assert.equal(response.status(), 200, (await response.text()).slice(0, 350));
  const row = page
    .locator("tr[data-export-id]")
    .filter({ has: page.locator("strong", { hasText: format === "xlsx" ? "Excel" : format.toUpperCase() }) })
    .first();
  const link = row.getByRole("link", { name: "ダウンロード" });
  await link.waitFor({ timeout: 30000 });
  const url = new URL(await link.getAttribute("href"), page.url()).href;
  const saved = page.waitForEvent("download");
  await link.click();
  const file = await saved;
  assert.match(file.suggestedFilename(), /\.zip$/u);
  const path = join(root, format + ".zip");
  await file.saveAs(path);
  const entries = await zipContents(path);
  const names = Object.keys(entries);
  assert.equal(names.length, 1);
  const [name] = names;
  assert.ok(name.endsWith(separate ? "-" + project.id + "." + format : "." + format), name);
  const bytes = entries[name];
  if (format === "csv") {
    const csv = bytes.toString("utf8");
    assert.match(csv, /Identifier/u);
    assert.match(csv, /Name/u);
    assert.ok(csv.includes(expected));
    assert.match(csv, /NPT-\d+/u);
  } else if (format === "json") {
    const rows = JSON.parse(bytes.toString("utf8"));
    const item = rows.find((entry) => entry.name === expected);
    assert.match(item?.identifier ?? "", /^NPT-\d+$/u);
  } else {
    const book = join(root, "workbook.zip");
    await writeFile(book, bytes);
    const files = await zipContents(book);
    assert.ok(files["xl/workbook.xml"] && files["xl/worksheets/sheet1.xml"]);
    const cells = (files["xl/sharedStrings.xml"] ?? files["xl/worksheets/sheet1.xml"]).toString("utf8");
    assert.ok(cells.includes(expected));
    assert.match(cells, /NPT-\d+/u);
  }
  return url;
}

export async function checkExports(owner, member, { slug, project }, origin, expected) {
  const tab = await owner.context().newPage();
  const scratch = await mkdtemp(join(tmpdir(), "plane-export-browser-"));
  try {
    await tab.goto(origin + "/" + slug + "/settings/");
    await tab.getByRole("link", { name: "エクスポート", exact: true }).click();
    await tab.waitForURL(origin + "/" + slug + "/settings/exports/");
    const csv = await download(tab, "csv", undefined, false, scratch, expected);
    await download(tab, "xlsx", project, true, scratch, expected);
    await member.goto(tab.url());
    const json = await download(member, "json", project, true, scratch, expected);
    await member.reload();
    const restored = member.locator("tr[data-export-id]");
    await restored.getByRole("link", { name: "ダウンロード" }).waitFor();
    assert.equal(await restored.count(), 1);
    assert.equal((await member.request.get(csv)).status(), 404);
    assert.equal((await tab.request.get(json)).status(), 404);
    return json;
  } finally {
    await tab.close();
    await rm(scratch, { recursive: true, force: true });
  }
}

export async function checkGuestExport(owner, member, row, { slug, project }, origin) {
  async function setRole(role) {
    const changed = owner.waitForResponse((r) => r.request().method() === "PATCH" && r.url().includes("/members/"));
    await row.locator("select").selectOption(role);
    assert.equal((await changed).status(), 200);
  }
  await setRole("5");
  const path = origin + "/api/workspaces/" + slug + "/export-issues/";
  assert.equal((await member.goto(origin + "/" + slug + "/settings/")).status(), 403);
  assert.equal(await member.getByRole("link", { name: "エクスポート", exact: true }).count(), 0);
  assert.equal((await member.goto(origin + "/" + slug + "/settings/exports/")).status(), 403);
  assert.equal(await member.locator("[name=provider]").count(), 0);
  assert.equal((await member.request.get(path + "?per_page=10&cursor=10:0:0")).status(), 403);
  assert.equal((await projectRequest(member, path, project.id)).status(), 403);
  await setRole("15");
}
