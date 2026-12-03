/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import assert from "node:assert/strict";
import { mkdir, readFile, writeFile } from "node:fs/promises";
import { join } from "node:path";
import { newPageSnapshot } from "../../resources/js/pages/document.ts";

// Called only after frontend_reference.mjs has provisioned its own disposable SQLite instance.
export async function captureGallery({context, gallerySession, origin, api, output, token, project, user, setClient}) {
  const workspace="/reference-team", projectPath=workspace+"/projects/"+project.id;
  const workspaceApi="/api/workspaces"+workspace, base=workspaceApi+"/projects/"+project.id+"/";
  async function save(path, data, method="POST") {
    const response=await api.fetch(origin+path,{method,data,headers:{Origin:origin,"X-CSRFToken":token}});
    assert.ok(response.ok(),path+" "+response.status()+" "+(response.ok()?"":(await response.text()).slice(0,450)));
    const body=await response.text();return body?JSON.parse(body):null;
  }
  await save(base,{cycle_view:true,module_view:true,page_view:true,intake_view:true,issue_views_view:true},"PATCH");
  const stateRows=await (await api.get(origin+base+"states/")).json();
  const archived=await save(base+"issues/",{name:"Completed design review",state_id:stateRows.find(s=>s.group==="completed").id});
  await save(base+"issues/"+archived.id+"/archive/",{});
  const issues=await (await api.get(origin+base+"issues/")).json();
  const examples = [
    ["ホーム画面のデザインを確認","started","high"],["チームの招待メールを更新","backlog","medium"],
    ["リリース手順をレビュー","unstarted","high"],["モバイル表示を確認","completed","low"],
  ];
  const examplesById=[];
  for (const [name,group,priority] of examples) {
    const item=await save(base+"issues/",{name,state_id:stateRows.find(s=>s.group===group).id,priority,assignee_ids:[user.id]});
    examplesById.push(item.id);
  }
  await save(base+"inbox-issues/", {issue:{name:"モバイル版の表示を調整",priority:"medium",description_html:"<p>プロジェクト一覧の表示幅を確認してください。</p>"}});
  const cycle=await save(base+"cycles/",{name:"Sprint 1",start_date:new Date(Date.now()-86400000*3).toISOString(),end_date:new Date(Date.now()+86400000*8).toISOString()});
  const module=await save(base+"modules/",{name:"Design"});
  await save(base+"cycles/"+cycle.id+"/cycle-issues/",{issues:examplesById});
  await save(base+"modules/"+module.id+"/issues/",{issues:examplesById.slice(0,2)});
  const view=await save(base+"views/",{name:"Team review",access:1,filters:{}});
  const workspaceView=await save(workspaceApi+"/views/",{name:"All projects",access:1,filters:{}});
  const document=await save(base+"pages/",{name:"Team notes",access:0,description_binary:newPageSnapshot("Team notes")});
  const hook=await save(workspaceApi+"/webhooks/",{url:origin+"/local-receiver",is_active:false});
  const board=await save(base+"project-deploy-boards/",{});
  const vars={workspaceSlug:"reference-team",projectId:project.id,userId:user.id,project:project.id,issueId:issues.results[0].id,
    workItem:"REF-"+issues.results[0].sequence_id,cycleId:cycle.id,moduleId:module.id,viewId:view.id,pageId:document.id,
    archivedIssueId:archived.id,webhookId:hook.id,globalViewId:workspaceView.id,profileViewId:"assigned",profileTabId:"general",tabId:"overview",anchor:board.anchor};
  const lines=(await readFile("docs/rewrite-inventory/frontend.csv","utf8")).trimEnd().split("\n").slice(1);
  const screens=lines.flatMap(line=>{
    const [kind,pattern]=line.split(",");
    if(!["web_route","space_route","admin_react_reference_route"].includes(kind))return [];
    let route=pattern.replace(/:(\w+)/gu,(_,key)=>{assert.ok(vars[key],key);return vars[key]});
    if(route.includes("*")) route=route.replace("*",route.includes("/projects/") && route.includes("/settings/") ? "members" : route.includes("settings") || route.startsWith("/profile/") ? "general" : "missing/deep");
    return [{pattern,kind,route}];
  });
  for(const tab of ["preferences","notifications","security","api-tokens"]) screens.push({pattern:"/settings/profile/"+tab,kind:"web_route",route:"/settings/profile/"+tab});
  for(const view of ["all-issues","assigned","created","subscribed"]) screens.push({pattern:"workspace-view-"+view,kind:"web_route",route:workspace+"/workspace-views/"+view+"/"});
  screens.push({pattern:"issue-pane",kind:"web_route",route:projectPath+"/issues/?issue="+issues.results[0].id},
    {pattern:"issue-create",kind:"web_route",route:projectPath+"/issues/?create=1"});
  screens.push({pattern:"project-create",kind:"web_route",route:workspace+"/projects/"},
    {pattern:"intake-closed",kind:"web_route",route:projectPath+"/intake/?currentTab=closed"});
  const signedOut=["/","/sign-up","/accounts/forgot-password","/accounts/reset-password","/god-mode/","/spaces/","/spaces/accounts/forgot-password","/spaces/accounts/reset-password","/spaces/issues/"+board.anchor]
    .map(route=>({pattern:"signed-out "+route.replace(board.anchor,":anchor"),route,kind:"anonymous"}));
  const report=[];
  const compare=process.env.PLANE_UI_REFERENCE_GALLERY==="1"?["reference","native"]:["native"];
  async function capture(entries, offset) {
  for(const client of compare){
    setClient(client);
    for(const [device,viewport] of [["desktop",{width:1440,height:950}],["mobile",{width:390,height:844}]]){
      const deviceContext=await gallerySession(viewport);
      const folder=join(output,client+"-"+device+"-gallery");await mkdir(folder,{recursive:true});
      let i=0;
      async function lane(){
        const page=await deviceContext.newPage();
        try{
          await page.setViewportSize(viewport);
          let apiErrors=[],pageErrors=[];page.on("pageerror",e=>pageErrors.push(e.message));page.on("response",r=>{const u=new URL(r.url());if(u.pathname.startsWith("/api/")&&r.status()>=400)apiErrors.push([u.pathname,r.status()]);});
          while(i<entries.length){
            const relative=i++;const index=offset+relative;const {route,kind,pattern}=entries[relative];apiErrors=[];pageErrors=[];
            const image=String(index+1).padStart(3,"0")+".png";
            const record={index:index+1,kind,pattern,route,device,client,image:client+"-"+device+"-gallery/"+image};
            try{
              const res=await page.goto(origin+route,{waitUntil:"domcontentloaded",timeout:20000});
              await page.waitForLoadState("networkidle",{timeout:5000}).catch(()=>{});
              if (pattern==="project-create" || pattern==="issue-create") {
                if (!await page.getByRole("dialog").count()) {
                  const caption=pattern==="project-create"?/プロジェクトを追加|Add project/i:/課題を追加|Add work item/i;
                  let button=page.getByRole("button",{name:caption}).first();
                  if(!await button.isVisible() && device==="mobile") button=page.getByRole("button",{name:pattern==="project-create"?"プロジェクト":"課題",exact:true}).first();
                  if(await button.isVisible()) await button.click();
                }
                await page.getByRole("dialog").first().waitFor({timeout:5000});
              }
              const dom=await page.evaluate(()=>{
                const boot=document.getElementById("plane-boot")?.textContent;
                return {screen:boot?JSON.parse(boot).screen:null,title:document.title,heading:document.querySelector("main h1,h1,main h2")?.textContent?.trim(),
                  text:document.body.innerText.trim().slice(0,2400),overflow:document.documentElement.scrollWidth>innerWidth+1,
                  alerts:[...document.querySelectorAll('[role=alert]')].filter(e=>e.getClientRects().length).map(e=>e.innerText.trim()).filter(Boolean)};
              });
              Object.assign(record,dom,{status:res?.status(),location:new URL(page.url()).pathname,apiErrors:[...apiErrors],pageErrors:[...pageErrors]});
              await page.screenshot({path:join(folder,image),animations:"disabled",timeout:9000});
            }catch(e){record.failure=e.message;delete record.image}
            report.push(record);
          }
        }finally{await page.close()}
      }
      try {await Promise.all(Array.from({length:4},lane))}finally{await deviceContext.close()}
      await writeFile(join(output,"gallery.json"),JSON.stringify(report,null,2));
      console.log(client,device,entries.length,"render checks");
    }
  }
  }
  await capture(screens,0);
  const memberCookies=await context.cookies();
  try {
    await context.clearCookies();
    await capture(signedOut,screens.length);
  } finally { await context.clearCookies(); await context.addCookies(memberCookies); }
  for (const row of report.filter(row=>row.client==="reference" && (row.kind==="space_route" || row.route.startsWith("/spaces/")))) {
    assert.doesNotMatch(row.text,/Yikes! That doesn't look good|Something went wrong/i,row.device+" "+row.route+" rendered the error boundary");
    if (["/spaces/:workspaceSlug/:projectId","/spaces/issues/:anchor","signed-out /spaces/issues/:anchor"].includes(row.pattern)) {
      assert.ok(row.text.includes("Reference work item") || examples.some(([name])=>row.text.includes(name)),row.device+" "+row.route+" missing published work items");
    }
  }
  const expectedErrors=new Set(["/*","/spaces/*","/god-mode/*"]);
  for (const row of report) assert.ok(row.image && !row.failure, row.client+" "+row.device+" "+row.pattern+" "+(row.failure || "capture"));
  for (const row of report.filter(r=>r.client==="native")) {
    const message=row.device+" "+row.pattern;
    assert.ok(row.image && !row.failure, message+" capture");
    assert.equal(row.status, expectedErrors.has(row.pattern)?404:200, message+" HTTP");
    assert.deepEqual(row.pageErrors, [], message+" JavaScript");
    assert.deepEqual(row.apiErrors, [], message+" API");
    assert.equal(row.overflow,false,message+" document width");
    assert.doesNotMatch(row.text,/\b(?:project_settings|workspace_settings|workspace_projects|notification|common_empty_state|settings_empty_state|work_item_state)\.[a-z_.]+\b/u,message+" translation");
  }

}
