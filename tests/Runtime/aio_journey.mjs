// Copyright (c) 2023-present Plane Software, Inc. and contributors.
// SPDX-License-Identifier: AGPL-3.0-only
// Run only against an isolated v1.5.1 acceptance fixture, after aio-upgrade.sh.
import assert from "node:assert/strict";
import { execFile, execFileSync } from "node:child_process";
import { readFile } from "node:fs/promises";
import { promisify } from "node:util";
import { setTimeout as wait } from "node:timers/promises";
import { chromium } from "playwright-core";

const [origin, receipt, container, dbContainer, database] = process.argv.slice(2);
assert.match(origin, /^http:\/\/127\.0\.0\.1:\d+$/);
assert.match(container, /^plane-native-[0-9a-f]{12}-plane-1$/);
assert.match(dbContainer, /^plane-aio-[a-z0-9-]+-database-1$/);
assert.match(database, /^plane_aio_copy[a-z0-9_]*$/);
assert.ok(process.env.DOCKER_CONTEXT, "Select the disposable Docker engine explicitly");
const tenant = JSON.parse(await readFile(receipt, "utf8"));
assert.equal(tenant.slug, "previous-aio");
const docker = (...args) => execFileSync("docker", args, { encoding: "utf8" }).trim();
const run = promisify(execFile);
const sql = ["exec", dbContainer, "psql", "-v", "ON_ERROR_STOP=1", "-U", "plane", "-d", database, "-Atc"];
const query = statement => docker(...sql, statement);
async function until(check, message) {
  for (let i = 0; i < 150; i++) {
    if (await check()) return;
    await wait(200);
  }
  assert.fail(message);
}
const browser = await chromium.launch({ channel: process.env.PLANE_TEST_BROWSER_CHANNEL });
let session = await browser.newContext({ baseURL: origin, locale: "ja-JP" });
async function write(method, path, data, expect, action = "data") {
  const { csrf_token: token } = await (await session.request.get("/auth/get-csrf-token/")).json();
  const response = await session.request.fetch(path, {
    method, headers: { Origin: origin, "X-CSRF-TOKEN": token }, maxRedirects: 0,
    [action]: action === "form" ? { ...data, csrfmiddlewaretoken: token } : data,
  });
  assert.equal(response.status(), expect, method + " " + path);
  return response;
}
const endpoint = "/api/workspaces/previous-aio/projects/" + tenant.project + "/issues/";
const file = "/api/assets/v2/workspaces/previous-aio/projects/" + tenant.project + "/" + tenant.asset + "/";
const assetBytes = Buffer.from("旧版から保持するファイル\n");
async function readLegacy() {
  const user = await (await session.request.get("/api/users/session/")).json();
  assert.equal(user.user.email, "aio-release@example.test");
  assert.equal((await (await session.request.get(endpoint + tenant.issue + "/")).json()).name, "移行前に登録した課題");
  const grant = await session.request.get(file, { maxRedirects: 0 });
  assert.equal(grant.status(), 302);
  const download = new URL(grant.headers().location, origin);
  assert.equal(download.origin, origin);
  assert.deepEqual(await (await session.request.get(download.href)).body(), assetBytes);
  const page = await session.newPage();
  const failures = [];
  page.on("response", response => { if (response.status() >= 400) failures.push([new URL(response.url()).pathname, response.status()]); });
  const pathname = "/previous-aio/browse/LEG-" + tenant.sequence + "/";
  const response = await page.goto(pathname);
  assert.equal(response.status(), 200);
  try {
    await page.getByRole("heading", { name: "移行前に登録した課題", exact: true }).waitFor();
  } catch (error) {
    console.error(new URL(page.url()).pathname, await page.locator("body").innerText(), failures);
    throw error;
  }
  await page.close();
}
const workerPid = () => docker("exec", container, "php", "-r", `
  foreach(glob('/proc/[0-9]*/cmdline') as $path){
    $args=explode(chr(0),@file_get_contents($path) ?: '');
    if(in_array('queue:work',$args,true)) echo basename(dirname($path));
  }
`);
try {
  const signed = await write("POST", "/auth/sign-in/", {
    email: "aio-release@example.test", password: "Old-AIO-Local-Verification-884!",
  }, 302, "form");
  assert.doesNotMatch(signed.headers().location, /error/i);
  await readLegacy();
  const anonymous = await browser.newContext({ baseURL: origin });
  assert.equal((await anonymous.request.get(file)).status(), 401);
  await anonymous.close();
  const pid1 = docker("exec", container, "cat", "/proc/1/cmdline");
  assert.match(pid1.split("\0").join(" "), /php artisan serve /);
  const tree = docker("top", container, "-eo", "pid,args");
  assert.match(tree, /schedule:work/);
  assert.match(tree, /http-router\.php/);
  const initial = workerPid();
  assert.match(initial, /^\d+$/);
  docker("exec", container, "php", "-r", "posix_kill(" + initial + ",SIGKILL);");
  await until(() => { const pid = workerPid(); return pid && pid !== initial; }, "worker was not replaced");
  const issue = await (await write("POST", endpoint, { name: "切替後に保存した課題" }, 201)).json();
  const attachment = await (await write("POST", endpoint + issue.id + "/issue-attachments/", {
    asset: { name: "after-cutover.txt", mimeType: "text/plain", buffer: Buffer.from("切替後の添付\n") },
  }, 201, "multipart")).json();
  const failed = query("select count(*) from laravel_mail_failed_jobs");
  const slug = "aio-drain-" + Date.now();
  const lock = run("docker", [...sql, "begin; lock table laravel_workspace_seeds in access exclusive mode; select pg_sleep(12); commit;"]);
  await until(() => query("select exists(select from pg_locks where relation='laravel_workspace_seeds'::regclass and mode='AccessExclusiveLock' and granted)") === "t", "lock was not acquired");
  const workspace = await (await write("POST", "/api/workspaces/", { name: "AIO drain", slug }, 201)).json();
  assert.match(workspace.id, /^[0-9a-f-]{36}$/);
  await until(() => query("select count(*) from laravel_mail_jobs where queue='domain' and reserved_at is not null and payload like '%" + workspace.id + "%'") === "1", "worker did not reserve the job");
  const started = performance.now();
  await run("docker", ["stop", "--time", "65", container]);
  const elapsed = (performance.now() - started) / 1000;
  await lock;
  assert.equal(docker("inspect", "--format", "{{.State.ExitCode}}", container), "0");
  assert.ok(elapsed < 35, "the supervisor waited beyond the completed job: " + elapsed);
  assert.equal(query("select count(*) from laravel_workspace_seeds where workspace_id='" + workspace.id + "'"), "1");
  assert.equal(query("select count(*) from projects where workspace_id='" + workspace.id + "'"), "1");
  assert.equal(query("select count(*) from laravel_mail_jobs where queue='domain' and payload like '%" + workspace.id + "%'"), "0");
  assert.equal(query("select count(*) from laravel_mail_failed_jobs"), failed);
  const savedSession = await session.storageState();
  await session.close();
  session = await browser.newContext({ baseURL: origin, locale: "ja-JP", storageState: savedSession });
  docker("start", container);
  await until(async () => (await session.request.get("/health").catch(() => undefined))?.status() === 200, "AIO failed to restart");
  await readLegacy();
  assert.equal((await (await session.request.get(endpoint + issue.id + "/")).json()).name, "切替後に保存した課題");
  const sink = process.env.PLANE_TEST_AIO_SMTP;
  let mailDrain;
  if (sink) {
    assert.match(sink, /^plane-aio-[a-f0-9]{10}-smtp$/);
    const delivered = query("select count(*) from laravel_mail_deliveries where state='sent'");
    await write("POST", "/auth/forgot-password/", { email: "aio-release@example.test" }, 200);
    const fileCount = marker => docker("exec", sink, "sh", "-c", "if test -f " + marker + "; then wc -l < " + marker + "; else echo missing; fi");
    await until(() => fileCount("/tmp/data-in-progress") !== "missing", "the SMTP server did not receive the reset message");
    const at = performance.now();
    await run("docker", ["stop", "--time", "65", container]);
    mailDrain = +( (performance.now() - at) / 1000 ).toFixed(2);
    assert.equal(docker("inspect", "--format", "{{.State.ExitCode}}", container), "0");
    assert.equal(fileCount("/tmp/accepted").trim(), "1");
    assert.equal(+query("select count(*) from laravel_mail_deliveries where state='sent'"), +delivered + 1);
    assert.equal(query("select count(*) from laravel_mail_jobs where queue='auth-mail'"), "0");
    docker("start", container);
    await until(async () => (await session.request.get("/health").catch(() => undefined))?.status() === 200, "AIO failed to restart after SMTP");
    assert.equal(fileCount("/tmp/accepted").trim(), "1");
  }
  console.log(JSON.stringify({ nativeIssue: issue.id, nativeAsset: attachment.id, drainSeconds: +elapsed.toFixed(2), seededProjects: 1, mailDrain }));
} finally {
  await browser.close();
}
