/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

/* eslint-disable no-await-in-loop -- Readiness polling stops as soon as the launched server responds. */
import { randomBytes } from "node:crypto";
import { spawn } from "node:child_process";
import { once } from "node:events";
import { existsSync } from "node:fs";
import { mkdir, mkdtemp, open, readFile, rm } from "node:fs/promises";
import { createServer } from "node:net";
import { tmpdir } from "node:os";
import { join } from "node:path";
import { setTimeout as delay } from "node:timers/promises";
import { chromium } from "playwright-core";

async function pickPort() {
  const probe = createServer();
  probe.listen(0, "127.0.0.1");
  await once(probe, "listening");
  const port = probe.address().port;
  await new Promise((resolve) => probe.close(resolve));
  return port;
}

async function run(command, args, env) {
  const child = spawn(command, args, { env, stdio: "inherit" });
  const [code, signal] = await once(child, "exit");
  if (code !== 0) throw new Error(command + " exited with " + (signal ?? code));
}

const fixture = await mkdtemp(join(tmpdir(), "plane-browser-sqlite-"));
let server, serverExit, log, smtp, smtpExit;
try {
  const port = await pickPort();
  const localOrigin = "http://127.0.0.1:" + port;
  const origin = process.env.PLANE_TEST_BROWSER_HOST ? "http://" + process.env.PLANE_TEST_BROWSER_HOST + ":" + port : localOrigin;
  const storage = join(fixture, "storage");
  await Promise.all(
    ["app", "framework/views", "framework/cache/data", "framework/plane", "framework/sessions", "logs"].map((dir) =>
      mkdir(join(storage, dir), { recursive: true })
    )
  );
  const env = {
    ...process.env,
    APP_ENV: "local",
    APP_KEY: "base64:" + randomBytes(32).toString("base64"),
    APP_URL: origin,
    WEB_URL: origin,
    ADMIN_BASE_URL: origin,
    SPACE_BASE_URL: origin,
    DB_CONNECTION: "sqlite",
    DB_DATABASE: join(storage, "framework/plane/database.sqlite"),
    DB_URL: "",
    PLANE_STORAGE_PATH: join(storage, "framework/plane"),
    LARAVEL_STORAGE_PATH: storage,
    PLANE_ASSET_DISK: "local",
    PLANE_DOCUMENT_CODEC: process.env.PLANE_DOCUMENT_CODEC || join(process.cwd(), "scripts/document-codec.mjs"),
    PLANE_TEST_FRESH_URL: origin,
  };
  if (process.env.PLANE_TEST_SUITE === "administration") {
    const smtpPort=await pickPort(),inboxPort=await pickPort();
    env.PLANE_TEST_INBOX="http://127.0.0.1:"+inboxPort;
    Object.assign(env,{SKIP_ENV_VAR:"0",EMAIL_HOST:"127.0.0.1",EMAIL_PORT:String(smtpPort),EMAIL_USE_TLS:"0",EMAIL_USE_SSL:"0",EMAIL_FROM:"local@example.test"});
    smtp=spawn("mailpit",["--smtp","127.0.0.1:"+smtpPort,"--listen","127.0.0.1:"+inboxPort,"--database",join(fixture,"mail.sqlite")],{stdio:"ignore"});
    smtpExit=once(smtp,"exit");
  }
  if (process.env.PLANE_TEST_SUITE === "integrations") {
    env.PLANE_INBOUND_SMTP_PORT=String(await pickPort());
    env.WEBHOOK_ALLOWED_IPS="127.0.0.1/32";
  }
  if (!env.PLANE_TEST_BROWSER_CHANNEL && !existsSync(chromium.executablePath()))
    env.PLANE_TEST_BROWSER_CHANNEL = "chrome";
  const php = process.env.PHP_BINARY || "php";
  log = await open(join(fixture, "server.log"), "w");
  server = spawn(php, ["artisan", "serve", "--host=127.0.0.1", "--port=" + port], {
    env,
    stdio: ["ignore", log.fd, log.fd],
  });
  serverExit = once(server, "exit");
  let ready = false,
    health = "startup";
  for (let i = 0; i < 100 && server.exitCode === null; i++) {
    try {
      const result = await fetch(localOrigin + "/api/instances/", { signal: AbortSignal.timeout(2000) });
      const body = await result.json();
      health = JSON.stringify({ status: result.status, setup: body.instance?.is_setup_done, error: body.message });
      if (result.ok && body.instance?.is_setup_done === false) {
        ready = true;
        break;
      }
    } catch {}
    await delay(100);
  }
  if (!ready)
    throw new Error(
      "Fresh SQLite server failed to become ready: " +
        health +
        "\n" +
        (await readFile(join(fixture, "server.log"), "utf8")).slice(-500)
    );
  const suites={
    administration:"tests/frontend/browser/administration.mjs",
    assets:"tests/frontend/browser/legacy-assets.mjs",
    attributes:"tests/frontend/browser/backtask-attributes.mjs",
    backtask:"tests/frontend/browser/backtask-mode.mjs",
    dashboard:"tests/frontend/browser/dashboard.mjs",
    intake:"tests/frontend/browser/public-intake.mjs",
    integrations:"tests/frontend/browser/backtask-integrations.mjs",
    issues:"tests/frontend/browser/issue-ui.mjs",
    actions:"tests/frontend/browser/issue-actions.mjs",
    pages:"tests/frontend/browser/page-editor-ui.mjs",
    searchHighlight:"tests/frontend/browser/search-highlight.mjs",
    markdown:"tests/frontend/browser/markdown.mjs",
    performance:"tests/rewrite/performance.mjs",
    wiki:"tests/frontend/browser/wiki-ui.mjs",
    roles:"tests/frontend/browser/backtask-roles.mjs",
  };
  const suite=process.env.PLANE_TEST_SUITE;
  if (suite && !Object.hasOwn(suites,suite)) throw new Error("Unknown isolated SQLite suite: "+suite);
  await run(process.execPath,["--test",suite?suites[suite]:"tests/frontend/browser/identity.test.mjs"],env);
} catch(error) {
  if (process.env.PLANE_TEST_DIAGNOSTICS === "1") {
    for (const file of ["server.log", "storage/logs/laravel.log"]) {
      try {console.error(file, (await readFile(join(fixture,file),"utf8")).slice(-4000))} catch {}
    }
  }
  throw error;
} finally {
  if (server && server.exitCode === null) {
    server.kill("SIGTERM");
    await serverExit;
  }
  if(smtp && smtp.exitCode===null) {smtp.kill("SIGTERM");await smtpExit;}
  await log?.close();
  await rm(fixture, { recursive: true, force: true });
}
