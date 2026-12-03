/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
// Compare real built reference layouts against a fresh same-origin SQLite API.
// Each output directory is newly created and contains only synthetic fixture evidence.
import assert from "node:assert/strict";
import { spawn } from "node:child_process";
import { randomBytes } from "node:crypto";
import { once } from "node:events";
import { existsSync } from "node:fs";
import { mkdir, mkdtemp, rm, writeFile, open } from "node:fs/promises";
import { createServer } from "node:net";
import { tmpdir } from "node:os";
import { join, resolve, sep } from "node:path";
import { pathToFileURL } from "node:url";
import { setTimeout as delay } from "node:timers/promises";
import { chromium } from "playwright-core";

async function freePort() {
  const server = createServer();
  server.listen(0, "127.0.0.1");
  await once(server, "listening");
  const { port } = server.address();
  await new Promise((done) => server.close(done));
  return port;
}

const root = process.cwd();
const port = await freePort();
const fixture = await mkdtemp(join(tmpdir(), "plane-ui-parity-fixture-"));
const output = await mkdtemp(join(process.argv[2] ?? tmpdir(), "plane-ui-parity-"));
const origin = "http://127.0.0.1:" + port;
const storage = join(fixture, "storage");
const env = { ...process.env, APP_ENV: "local", APP_KEY: "", PLANE_RUNTIME: "native", APP_URL: origin, WEB_URL: origin,
  ADMIN_BASE_URL: origin, SPACE_BASE_URL: origin, DB_CONNECTION: "sqlite", DB_URL: "",
  DB_DATABASE: join(storage, "framework/plane/database.sqlite"), LARAVEL_STORAGE_PATH: storage,
  WEBHOOK_ALLOWED_HOSTS: "127.0.0.1", PLANE_STORAGE_PATH: join(storage, "framework/plane"), PLANE_ASSET_DISK: "local" };
const processes = [];
let browser, log;
const records = [];
try {
  for (const dir of ["app", "framework/views", "framework/cache/data", "framework/sessions", "logs"])
    await mkdir(join(storage, dir), { recursive: true });
  log = await open(join(fixture, "http.log"), "w");
  const run = (cmd, args, options) => {
    const child = spawn(cmd, args, { env, stdio: ["ignore", log.fd, log.fd], ...options });
    processes.push([child, once(child, "exit")]);
  };
  run("php", ["artisan", "serve", "--host=127.0.0.1", "--port=" + port]);
  const ssrPort = await freePort();
  const spaceOrigin = "http://127.0.0.1:" + ssrPort;
  run("./node_modules/.bin/react-router-serve", ["./build/server/index.js"], { cwd: join(root, "apps/space"),
    env: { ...env, NODE_ENV: "production", HOST: "127.0.0.1", PORT: String(ssrPort), VITE_API_BASE_URL: origin, PLANE_TEST_REFERENCE_ORIGIN: origin,
      NODE_OPTIONS: [process.env.NODE_OPTIONS, "--import="+pathToFileURL(join(root,"tests/rewrite/space_reference_fetch.mjs")).href].filter(Boolean).join(" ") } });
  for (const endpoint of [origin + "/api/instances/", spaceOrigin + "/spaces/"]) {
    let ready = false;
    for (let i = 0; i < 100 && !ready; i++) {
      try { ready = (await fetch(endpoint, { signal: AbortSignal.timeout(1000) })).ok; } catch {}
      if (!ready) await delay(120);
    }
    assert.ok(ready, "Server did not become ready: " + endpoint);
  }
  browser = await chromium.launch({ channel: existsSync(chromium.executablePath()) ? undefined : "chrome", headless: true });
  const context = await browser.newContext({ viewport: { width: 1440, height: 950 }, locale: "ja-JP", serviceWorkers: "block" });
  const page = await context.newPage();
  let calls = [], errors = [];
  let client = "reference";
  page.on("pageerror", (error) => errors.push(error.message));
  page.on("response", (res) => {
    const { pathname: path, searchParams } = new URL(res.url());
    const query = Object.fromEntries([...searchParams].filter(([key]) => ["tab", "type", "project_ids", "group_by", "x_axis", "date_filter", "fields", "assignees", "created_by", "subscriber", "subscribers", "priority", "filters", "pql", "sub_issue", "sub_group_by", "order_by", "per_page", "cursor", "display_filters", "expand", "layout", "query_type", "count"].includes(key)));
    if (/^\/(?:api|auth)\//u.test(path)) {
      const call = { path, query, parameterNames: [...searchParams.keys()], method: res.request().method(), status: res.status() };
      calls.push(call);
      if (call.status === 400 && path === "/api/workspaces/reference-team/issues/") {
        void res.text().then(body => { call.error = body.slice(0, 800); }).catch(() => {});
      }
    }
  });
  const intercept = async (route) => {
    const req = route.request(), url = new URL(req.url());
    if (url.origin !== origin) return route.abort("blockedbyclient");
    if (client === "native" || /^\/(?:api|auth|live)\//u.test(url.pathname)) return route.continue();
    const [, prefix] = /^\/(god-mode|spaces)(?:\/|$)/u.exec(url.pathname) ?? [];
    const app = prefix === "god-mode" ? "admin" : prefix === "spaces" ? "space" : "web";
    const dir = join(root, "apps", app, "build/client");
    // React Router also serves route discovery and data requests from the Space server.
    // Its __manifest endpoint must see the same URLs as the original browser client.
    if (app === "space") {
      const response = await route.fetch({url: spaceOrigin + url.pathname + url.search, maxRedirects: 0});
      return route.fulfill({response});
    }
    if (req.resourceType() === "document") return route.fulfill({path: join(dir,"index.html")});
    const relative = prefix ? url.pathname.slice(prefix.length + 1) : url.pathname;
    const asset = resolve(dir, "." + relative);
    if (asset.startsWith(dir + sep) && existsSync(asset)) return route.fulfill({ path: asset });
    return route.continue();
  };
  await context.route("**/*",intercept);

  async function capture(name, path, interact) {
    calls = []; errors = [];
    await page.goto(origin + path, { waitUntil: "domcontentloaded" });
    await page.waitForLoadState("networkidle", { timeout: 6500 }).catch(() => {});
    if (interact) await interact();
    await delay(550);
    const dom = await page.evaluate(() => ({
      title: document.title, text: document.body.innerText.replace(/\n{2,}/gu, "\n").slice(0, 3200),
      headings: [...document.querySelectorAll("h1,h2,h3")].map((n) => n.innerText).filter(Boolean).slice(0, 20),
      links: [...document.querySelectorAll("a[href]")].filter((n) => n.getClientRects().length)
        .map((n) => [n.textContent.trim().slice(0, 45), n.getAttribute("href")]).slice(0, 45),
      css: [...document.styleSheets].filter((sheet) => sheet.href).map((sheet) => new URL(sheet.href).pathname),
      shell: Boolean(document.querySelector(".desktop-app-container")),
      backtask: document.querySelector("#plane-boot") ? JSON.parse(document.querySelector("#plane-boot").textContent).backtask : undefined,
    }));
    if (client === "native" && path.startsWith("/reference-team/")) assert.equal(dom.backtask, false, path);
    await page.screenshot({ path: join(output, name + ".png") });
    records.push({ name, client, viewport: page.viewportSize(), path, location: new URL(page.url()).pathname, dom, calls: [...calls], errors: [...errors] });
    await writeFile(join(output, "reference.json"), JSON.stringify(records, null, 2));
  }
  const api = context.request;
  const csrf = async (path) => (await (await api.get(origin + path)).json()).csrf_token;
  const first = await (await api.get(origin + "/api/instances/")).json();
  assert.equal(first.instance.is_setup_done, false);
  await capture("admin-setup", "/god-mode/");
  const adminToken = await csrf("/api/instances/admins/csrf/");
  const email = "parity@example.test", password = "Ab9!" + randomBytes(15).toString("hex");
  async function form(path, token, data) {
    const res = await api.post(origin + path, { form: { ...data, csrfmiddlewaretoken: token }, headers: { Origin: origin }, maxRedirects: 0 });
    assert.equal(res.status(), 302, path);
    assert.ok(!(res.headers().location ?? "").includes("error_code"), path + " returned a form error");
  }
  await form("/api/instances/admins/sign-up/", adminToken, { email, password, first_name: "Parity" });
  await capture("web-signin", "/");
  await capture("admin-general", "/god-mode/general/");
  await capture("space-home", "/spaces/");
  const token = await csrf("/auth/get-csrf-token/");
  await form("/auth/sign-in/", token, { email, password });
  async function mutate(method, path, data) {
    const res = await api.fetch(origin + path, { method, data, headers: { "X-CSRFToken": token, Origin: origin } });
    assert.ok(res.ok(), path + " " + res.status());
    return res.json();
  }
  await mutate("POST", "/api/workspaces/", { name: "Reference team", slug: "reference-team" });
  const planeMode = await mutate("PATCH", "/api/workspaces/reference-team/backtask-mode/", { enabled: false });
  assert.equal(planeMode.enabled, false, "reference gallery uses the standard Plane layout");
  const project = await mutate("POST", "/api/workspaces/reference-team/projects/", { name: "Reference project", identifier: "REF" });
  const issue = await mutate("POST", "/api/workspaces/reference-team/projects/" + project.id + "/issues/", { name: "Reference work item" });
  await mutate("PATCH", "/api/users/me/onboard/", { is_onboarded: true });
  const session = await (await api.get(origin + "/api/users/session/")).json();
  const workspacePath = "/reference-team/";
  const profile = workspacePath + "profile/" + session.user.id + "/";
  await capture("project-list", workspacePath + "projects/");
  await capture("issues", workspacePath + "projects/" + project.id + "/issues/");
  await capture("web-settings", workspacePath + "settings/");

  const screens = new Map([
    ["workspace", workspacePath],
    ...["notifications", "drafts", "stickies", "active-cycles", "analytics/overview", "analytics/work-items"]
      .map((section) => [section.replaceAll("/", "-"), workspacePath + section + "/"]),
    ["profile", profile],
    ...["assigned", "created", "subscribed", "activity"].map((section) => ["profile-" + section, profile + section + "/"]),
  ]);
  if (process.env.PLANE_PROBE_ANALYTICS === "1") {
    const projectPath = workspacePath + "projects/" + project.id + "/";
    for(const face of ["reference","native"]){
      client=face;
      await capture(face+"-project-analytics",projectPath+"issues/",async()=>{
        await page.getByRole("button",{name:"アナリティクス",exact:true}).first().click();
        await page.getByText("作成／解決",{exact:true}).first().waitFor();
      });
    }
    client="reference";
  }
  if (process.env.PLANE_PROBE_WORKSPACE_VIEWS === "1") {
    const projectApi = "/api/workspaces/reference-team/projects/" + project.id + "/";
    const projectPath = workspacePath + "projects/" + project.id + "/";
    const states = await (await api.get(origin + projectApi + "states/")).json();
    const archived = await mutate("POST", projectApi + "issues/", { name: "Archived reference issue", state_id: states.find(state => state.group === "completed").id });
    const archivedResult = await api.post(origin + projectApi + "issues/" + archived.id + "/archive/", {headers: {Origin: origin,"X-CSRFToken":token}});
    assert.ok(archivedResult.ok());
    await capture("reference-issue-detail", workspacePath + "browse/REF-" + issue.sequence_id + "/");
    await capture("reference-issue-pane", projectPath + "issues/?issue=" + issue.id);
    await capture("reference-issue-archive-list", projectPath + "archives/issues/");
    await capture("reference-issue-archive-detail", projectPath + "archives/issues/" + archived.id + "/");
    for (const name of ["all-issues","assigned","created","subscribed"]) {
      await capture("reference-workspace-view-"+name,workspacePath+"workspace-views/"+name+"/");
    }
  }
  if (process.env.PLANE_PROBE_EDITOR_SEARCH === "1") {
    const path = workspacePath + "browse/REF-"+issue.sequence_id+"/";
    await capture("reference-editor-mention", path, async () => {
      const editor = page.locator('[contenteditable="true"]').last();
      await editor.click();
      const fetched = page.waitForResponse(r => r.url().includes("/entity-search/") && new URL(r.url()).searchParams.get("query")==="pari");
      await page.keyboard.type("@pari",{delay:80});
      const response = await fetched;
      assert.equal(response.status(),200);
      assert.equal((await response.json()).user_mention[0].member__id,session.user.id);
    });
    await capture("reference-editor-parent", path, async () => {
      const picker = page.waitForResponse(r => r.url().includes("/search-issues/"));
      await page.getByText("親課題を追加",{exact:true}).first().click();
      const response=await picker;
      assert.ok(response.ok(), "Parent search failed: "+response.status());
      assert.ok(Array.isArray(await response.json()));
    });
  }
  if (process.env.PLANE_PROBE_SUBSCRIPTIONS === "1") {
    const path = workspacePath+"browse/REF-"+issue.sequence_id+"/";
    for(const face of ["reference","native"]){
      client = face;
      await capture(face+"-subscription",path,async()=>{
        const button=page.getByRole("button",{name:/^(購読|購読解除)$/u,exact:true});
        await button.waitFor();
        const before=(await button.innerText()).trim();
        for(let i=0;i<2;i++){
          const method=(await button.innerText()).trim()==="購読解除"?"DELETE":"POST";
          const response=page.waitForResponse(res=>res.request().method()===method && res.url().endsWith("/subscribe/"));
          await button.click();
          const result=await response;
          assert.ok(result.ok(),face+" "+method+" "+result.status()+" "+(await result.text()).slice(0,150)+" headers: "+Object.keys(await result.request().allHeaders()).join(",")+" cookies: "+(await context.cookies()).map(c=>c.name).join(","));
          await page.getByRole("button",{name:method==="POST"?"購読解除":"購読",exact:true}).waitFor();
        }
        assert.equal((await button.innerText()).trim(),before);
      });
    }
    client="reference";
  }
  if (process.env.PLANE_PROBE_PROFILE_BOARD === "1") {
    await page.goto(origin + profile + "created/");
    await page.getByRole("tab", {name: "ボードレイアウト"}).click();
    await capture("reference-profile-board", profile + "created/");
    assert.match(records.at(-1).dom.text, /Reference work item/u,"The original board must render the visible issue in its lane.");
    await page.getByRole("tab", {name: "リストレイアウト"}).click();
  }
  if (process.env.PLANE_UI_GALLERY === "1") {
    const { captureGallery } = await import("./frontend_gallery.mjs");
    async function gallerySession(viewport) {
      const isolated = await browser.newContext({viewport,locale:"ja-JP",serviceWorkers:"block"});
      await isolated.addCookies(await context.cookies());
      await isolated.route("**/*",intercept);
      return isolated;
    }
    await captureGallery({ context, gallerySession, origin, api, output, token, project, user: session.user, setClient: (mode) => { client = mode; } });
  } else if (process.env.PLANE_PERSONAL_JOURNEY_ONLY !== "1") for (const surface of ["reference", "native"]) {
    client = surface;
    for (const [device, viewport] of [["desktop", { width: 1440, height: 950 }], ["mobile", { width: 390, height: 844 }]]) {
      await page.setViewportSize(viewport);
      for (const [name, path] of screens) {
        await capture(surface + "-" + device + "-" + name, path);
      }
    }
  }
  if (process.env.PLANE_UI_GALLERY !== "1") {
    client = "native";
    if (process.env.PLANE_PROBE_SIDEBAR === "1") {
      const {checkSidebarRoutes,checkSidebar}=await import("../frontend/browser/sidebar.mjs");
      const projectApi="/api/workspaces/reference-team/projects/"+project.id+"/";
      assert.equal((await api.patch(origin+projectApi,{data:{cycle_view:true,module_view:true},headers:{Origin:origin,"X-CSRFToken":token}})).status(),200);
      const issuePath=workspacePath+"projects/"+project.id+"/issues/";
      for (const face of ["reference","native"]) {
        client=face;
        await page.setViewportSize({width:1440,height:950});
        await capture(face+"-desktop-project-sidebar",issuePath);
        await page.setViewportSize({width:390,height:844});
        await capture(face+"-mobile-project-sidebar",issuePath);
        const toggle=face==="native"?page.locator(".mobile-toggle"):page.getByRole("button",{name:"サイドバーを展開",exact:true});
        await capture(face+"-mobile-project-drawer",issuePath,()=>toggle.first().click());
      }
      await page.setViewportSize({width:1440,height:950});
      await checkSidebarRoutes(page,{slug:"reference-team",project,origin});
      await checkSidebar(page,{slug:"reference-team",project,origin});
    }
    const {personalJourney} = await import("./personal_journey.mjs");
    try {
      await personalJourney({page,api,origin,workspacePath,project,capture});
    } catch (error) {
      await page.screenshot({path:join(output,"failed-personal-action.png")});
      await writeFile(join(output,"failed-personal-action.json"),JSON.stringify({path:new URL(page.url()).pathname,
        visible:await page.locator("body").innerText(),calls,errors},null,2));
      throw new Error("Personal action failed. Evidence: "+output,{cause:error});
    }
    if (process.env.PLANE_PROBE_ISSUE_RELATIONS === "1") {
      const {checkIssueRelationships}=await import("../frontend/browser/issue-relationships.mjs");
      const call=async(method,path,data)=>{
        const res=await api.fetch(origin+path,{method,data,headers:{Origin:origin,"X-CSRFToken":token}});
        assert.ok(res.ok(),method+" "+path+" "+res.status());
        return res;
      };
      await checkIssueRelationships(page,{origin,project,slug:"reference-team",item:issue,call});
    }
    if (process.env.PLANE_PROBE_NOTIFICATIONS === "1") {
      const teammate = await browser.newContext({locale:"ja-JP"});
      try {
        const account = teammate.request;
        const memberCsrf = (await (await account.get(origin+"/auth/get-csrf-token/")).json()).csrf_token;
        const email = "inbox-member@example.test";
        const signed = await account.post(origin+"/auth/sign-up/",{form:{email,password,csrfmiddlewaretoken:memberCsrf},headers:{Origin:origin},maxRedirects:0});
        assert.equal(signed.status(),302);
        const member = (await (await account.get(origin+"/api/users/session/")).json()).user;
        await mutate("POST","/api/workspaces/reference-team/members/",{email,role:15});
        const base="/api/workspaces/reference-team/projects/"+project.id+"/";
        await mutate("POST",base+"members/",{members:[{member_id:member.id,role:15}]});
        const title="受信箱の確認";
        const created=await account.post(origin+base+"issues/",{data:{name:title},headers:{Origin:origin,"X-CSRFToken":memberCsrf}});
        assert.equal(created.status(),201);
        const assigned=await api.patch(origin+base+"issues/"+(await created.json()).id+"/",{data:{assignee_ids:[member.id]},headers:{Origin:origin,"X-CSRFToken":token}});
        assert.equal(assigned.status(),204);
        const {checkReceivedNotification}=await import("../frontend/browser/comments.mjs");
        await checkReceivedNotification(await teammate.newPage(),origin+"/reference-team",title);
      } finally {await teammate.close();}
    }
    const checked=records.filter(record=>record.name.startsWith("native-")||record.name.startsWith("reference-"));
    for (const record of checked) {
      assert.deepEqual(record.errors, [], record.name+" browser errors");
      assert.deepEqual(record.calls.filter(call=>call.status>=400), [], record.name+" API errors");
      if (record.client === "native") {
        assert.doesNotMatch(record.dom.text,/\b(?:notification|work_item_state|common|workspace_analytics|workspace_empty_state|profile|active_workspace_analytics)\.[a-z_]+/u, record.name+" contains an untranslated UI key");
      }
      assert.doesNotMatch(record.dom.text,/Looks like something went wrong|Not Authorized!/u,record.name+" rendered a reference error");
    }
  }
  console.log(output);
} finally {
  await browser?.close();
  for (const [child, exit] of processes.reverse()) {
    if (child.exitCode === null && child.signalCode === null) child.kill("SIGTERM");
    await exit;
  }
  await log?.close();
  await rm(fixture, { recursive: true, force: true });
}
