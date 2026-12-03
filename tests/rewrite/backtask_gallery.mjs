/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import assert from "node:assert/strict";
import {mkdir,writeFile} from "node:fs/promises";
import {join} from "node:path";
import {newPageSnapshot} from "../../resources/js/pages/document.ts";

export async function captureBacktask({context, origin, projectUrl, projectApi, project, actor, write, issue, output}) {
  const home="/sample-team/", settings=home+"settings/projects/"+project.id+"/", projectPath=suffix=>projectUrl+suffix;
  const wiki=await(await write(projectApi+"wiki/",{title:"リリースの手順",tags:["運用"],body:"# 公開の前に\n\nチェック項目を記録します。"})).json();
  await write(projectApi+"wiki/"+wiki.id+"/",{base_version:1,body:"# 公開の前に\n\n担当者と公開日を確認します。\n\n## 完了後\n\nチームへお知らせします。"},{method:"PATCH"});
  const doc=await(await write(projectApi+"pages/",{name:"チームの議事録",access:0,description_binary:newPageSnapshot("チームの議事録")})).json();
  const release=await(await write(projectApi+"backtask-attributes/versions/",{name:"12月リリース",position:0,start_date:"2026-12-01",due_date:"2026-12-28"})).json();
  const category=await(await write(projectApi+"backtask-attributes/categories/",{name:"導入準備",position:0})).json();
  const type=await(await write(projectApi+"backtask-attributes/types/",{name:"改善",position:0,color:"#287c63",title_template:"改善案をレビュー",body_template:"目的\n\n受け入れ条件"})).json();
  await write(projectApi+"backtask-attributes/custom-fields/",{name:"受付番号",kind:"text",position:0});
  await write(projectApi+"issues/"+issue.id+"/",{milestone_ids:[release.id],assignee_ids:[actor],category_ids:[category.id],type_id:type.id},{method:"PATCH"});
  for(const [name,priority,date] of [["画面遷移図の更新","medium","2026-12-20"],["リリースノートの文言を決める","high","2026-12-23"],["初回設定ガイドを公開する","low","2026-12-27"]]){
    await write(projectApi+"issues/",{name,assignee_ids:[actor],milestone_ids:[release.id],type_id:type.id,priority,start_date:"2026-12-08",target_date:date});
  }
  const workspaceApi="/api/workspaces/sample-team/";
  await write(workspaceApi+"user-favorite-projects/",{project:project.id});
  await write(workspaceApi+"backtask-teams/",{name:"プロダクト設計",description:"リリース準備とデザインレビュー",members:[actor],projects:[project.id]});
  await write(workspaceApi+"backtask-operations/announcements/",{title:"12月のリリース予定",body:"レビューと公開手順はプロジェクトWikiで確認できます。",published:true});
  await write(projectApi+"shared-files/",{kind:"folder",name:"デザイン資料"});
  const csrf=(await(await context.request.get(origin+"/auth/get-csrf-token/")).json()).csrf_token;
  const file=await context.request.post(origin+projectApi+"shared-files/",{headers:{Origin:origin,"X-CSRFToken":csrf},multipart:{kind:"file",file:{name:"レビュー項目.txt",mimeType:"text/plain",buffer:Buffer.from("画面遷移\n権限\nモバイル表示\n")}}});
  assert.ok(file.ok(),String(file.status()));
  const previous=await(await write(workspaceApi+"projects/",{name:"秋のリリース",identifier:"AUTUMN"})).json();
  const previousApi=workspaceApi+"projects/"+previous.id+"/";
  const archivedIssue=await(await write(previousApi+"issues/",{name:"リリース記録を保管する"})).json();
  await write(previousApi+"archive/",{});
  const detail=home+"browse/DESIGN-"+issue.sequence_id+"/", wikiPath=projectPath("wiki/"+wiki.id+"/");
  const button=(title,selector)=>async page=>(selector?page.locator(selector):page).getByRole("button",{name:title,exact:true}).first().click({timeout:5000});
  const operationsTab=index=>async page=>{
    await page.locator(".bt-ops>nav button").nth(index).click({timeout:5000});
    const panel=index===1?".bt-ops .policy textarea":index===2?".bt-ops .entries":".bt-ops dl";
    await page.locator(panel).first().waitFor({timeout:5000});
  };
  const scenes=[
    ["ダッシュボード",home],["プロジェクト一覧",home+"projects/"],["アーカイブ済みプロジェクト",home+"projects/archives/"],
    ["自分の課題",home+"workspace-views/assigned/"],["保存したビュー",home+"workspace-views/"],["通知",home+"notifications/"],
    ["メンバーのプロフィール",home+"profile/"+actor+"/"],["最近見た項目",home+"backtask/recent/"],["お気に入り",home+"backtask/favorites/"],
    ["ウォッチリスト",home+"backtask/watching/"],["横断検索",home+"backtask/search/?q="+encodeURIComponent("デザイン")],["横断ガント",home+"backtask/gantt/"],
    ["プロジェクトホーム",projectPath("home/")],["課題一覧",projectPath("issues/")],["詳細検索",projectPath("issues/"),async p=>p.locator(".bt-advanced summary").click()],
    ["課題を作成",projectPath("issues/?create=1")],["課題の詳細",detail],["一括更新",projectPath("issues/"),button("一括更新")],
    ["CSV登録",projectPath("issues/"),button("CSV登録")],["ボード",projectPath("board/")],["ガント",projectPath("gantt/")],
    ["日程の変更",projectPath("gantt/"),button("日程を変更")],["印刷",projectPath("gantt/"),async p=>{await p.locator(".bt-chart-actions summary").click();await button("印刷",".bt-chart-actions")(p);await p.locator(".bt-print-preview tbody tr").first().waitFor()}],
    ["Wiki ホーム",projectPath("wiki/")],["Wiki 本文",wikiPath],["Wiki の新規ページ",wikiPath,button("ページを追加",".wiki-header")],
    ["Wiki インポート",wikiPath,button("インポート",".wiki-header")],["ドキュメント一覧",projectPath("pages/")],["ドキュメント編集",projectPath("pages/"+doc.id+"/")],
    ["共有ファイル",projectPath("files/")],["プロジェクト設定",settings],["プロジェクトメンバー",settings+"members/"],["ワークフローの状態",settings+"states/"],
    ["種別とテンプレート",settings+"attributes/"],["メール登録とWebhook",settings+"integrations/"],
    ["ワークスペースの一般設定",home+"settings/"],["チーム",home+"settings/teams/"],["メンバー",home+"settings/members/"],
    ["プロジェクトの管理",home+"settings/projects/"],["お知らせ",home+"settings/operations/"],
    ...["メールと稼働日","監査履歴","データ保守"].map((label,i)=>[label,home+"settings/operations/",operationsTab(i+1)]),
    ["個人カレンダー",home+"settings/calendar/"],["プロフィール設定","/settings/profile/"],["メール通知の設定","/settings/profile/notifications/"],
    ["アカウントのセキュリティ","/settings/profile/security/"],["個人アクセストークン","/settings/profile/api-tokens/"],
    ["マイルストーンのバーンダウン",projectPath("home/"),async page=>{
      await page.locator(".bt-milestones select").selectOption(release.id);
      await page.locator(".bt-milestones figure svg").waitFor();
    }],
    ["Wikiの版比較",wikiPath,async page=>{
      await button("バージョン履歴")(page);
      await page.locator("[name=wiki_version_from]").selectOption("1");
      await page.locator(".wiki-history .wiki-diff [data-change=add]").first().waitFor();
    }],
    ["Wikiの編集",wikiPath,async page=>{
      await button("編集")(page);
      await page.locator("textarea[name=wiki_body]").waitFor();
      assert.match(await page.locator("textarea[name=wiki_body]").inputValue(),/担当者/);
    }],
    ...["カテゴリー","マイルストーンとバージョン","カスタム属性","表示設定とインポート"].map((label,i)=>[
      label,settings+"attributes/",async page=>{
        await page.locator(".attribute-settings nav button").nth(i+1).click();
        if(i===3)await page.locator("[name=settings_json]").waitFor();
      }
    ]),
    ["アーカイブのプロジェクトホーム",home+"projects/"+previous.id+"/",async page=>page.locator(".archive-card").waitFor()],
    ["アーカイブの課題詳細",home+"browse/AUTUMN-"+archivedIssue.sequence_id+"/",async page=>page.locator(".archive-card").waitFor()]
  ];
  const screenIds=("D01 D02 P04.1 D03 I03 D06 D08 D04.1 D04.2 D07 D05 D09 P01 I01 I02 I04 I06 I13 I14 B01 G01 G02 I15 W01 W02 W03.1 W09 C01 C02 F01 J01 J02 J03 J04 J12 S01 S03 S02 S04 S09 S05 S07 S08 U05 U01 U02 U03 U04 G04 W05 W03.2 J05 J06 J07 J08 P04.2 P04.3").split(" ");
  assert.equal(screenIds.length,scenes.length);
  const report=[];
  await mkdir(output,{recursive:true});
  const viewports=[["desktop",1440,950],["laptop",1024,768],["tablet",768,1024],["mobile",390,844]];
  for(const [device,width,height] of viewports) {
    const browser=context.browser();
    const isolate=await browser.newContext({locale:"ja-JP",viewport:{width,height},storageState:await context.storageState()});
    let cursor=0;
    async function capture(){
      const page=await isolate.newPage();
      let errors=[],api=[];
      page.on("pageerror",error=>errors.push(error.message));
      page.on("response",response=>{if(new URL(response.url()).pathname.startsWith("/api/") && response.status()>=400) api.push([new URL(response.url()).pathname,response.status()]);});
      try {
        while(cursor<scenes.length){
          const index=cursor++, [name,route,open]=scenes[index];
          errors=[];api=[];const image=device+"-"+String(index+1).padStart(2,"0")+".png";
          const entry={id:screenIds[index],name,device,width,height,role:"workspace-admin",engine:process.env.PLANE_TEST_ENGINE||"chromium",route,image};
          try{
            const response=await page.goto(origin+route,{waitUntil:"networkidle",timeout:20000});
            assert.equal(response?.status(),200);
            if(open)await open(page);
            if(entry.id!=="W03.2")await page.waitForLoadState("networkidle");
            await page.evaluate(()=>document.fonts.ready.then(()=>true));
            assert.deepEqual(errors,[]);assert.deepEqual(api,[]);
            assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth+1),false,"width");
            await page.screenshot({path:join(output,image),animations:"disabled"});
          }catch(e){entry.failure=e.message;delete entry.image}
          report.push(entry);
        }
      }finally{await page.close()}
    }
    // Keep the Firefox process within the same memory budget as a single interactive session.
    const parallelPages = process.env.PLANE_TEST_ENGINE === "firefox" ? 1 : 3;
    try{await Promise.all(Array.from({length:parallelPages},capture))}finally{await isolate.close()}
  }
  await writeFile(join(output,"screens.json"),JSON.stringify(report,null,2));
  const failures=report.filter(r=>r.failure);assert.deepEqual(failures.map(r=>[r.name,r.device,r.failure]),[]);
  const esc=value=>value.replaceAll("&","&amp;").replaceAll("<","&lt;").replaceAll('"',"&quot;");
  const items=scenes.map(([name],i)=>`<article><h2>${esc(name)}</h2><div>${["desktop","mobile"].map(device=>{const file=device+"-"+String(i+1).padStart(2,"0")+".png";return `<a href="${file}"><img loading="lazy" src="${file}" alt="${esc(name)} ${device==="mobile"?"スマートフォン":"PC"}"></a>`}).join("")}</div></article>`).join("");
  await writeFile(join(output,"index.html"),`<!doctype html><html lang="ja"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Backlog互換モードの画面</title><style>*{box-sizing:border-box}body{margin:auto;max-width:1400px;padding:24px;color:#25332f;background:#f5f7f6;font:15px system-ui,sans-serif}h1{font-size:24px}h2{font-size:16px}article{background:white;border:1px solid #d2dad6;border-radius:8px;padding:16px;margin:20px 0}article div{display:grid;grid-template-columns:minmax(0,3.7fr) minmax(0,1fr);gap:12px}img{display:block;width:100%;height:auto;border:1px solid #dde3e0}@media(max-width:600px){body{padding:10px}article{padding:8px}article div{grid-template-columns:1fr}article a:nth-child(2){max-width:220px}}</style><h1>Backlog互換モードの画面</h1><p>同じ架空チームをPC幅1440pxとスマートフォン幅390pxで表示。画像を開くと原寸で確認できます。</p>${items}</html>`);
}
