/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import { readFile, writeFile } from "node:fs/promises";
import { join } from "node:path";

// Embed only capture metadata so the report also opens directly from disk.
const output = process.argv[2];
const rows = JSON.parse(await readFile(join(output, "gallery.json"), "utf8")).map(
  ({ index, pattern, device, client, image, status, failure, pageErrors, apiErrors, overflow }) =>
    ({ index, pattern, device, client, image, status, failure, pageErrors, apiErrors, overflow })
);
const safe = JSON.stringify(rows).replaceAll("<", "\\u003c");
await writeFile(join(output, "index.html"), `<!doctype html>
<html lang="ja"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Plane 画面比較</title><style>
*{box-sizing:border-box}body{margin:0;color:#23272a;background:#f5f6f7;font:14px system-ui,sans-serif}
header{background:white;padding:14px 20px;border-bottom:1px solid #dadde1;display:flex;gap:12px;align-items:center;flex-wrap:wrap}
h1{font-size:18px;margin:0 12px 0 0}select,button{background:white;color:inherit;padding:5px 8px;border:1px solid #b4b8c0;border-radius:4px;font:inherit;max-width:100%}
main{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;padding:12px}figure{margin:0;min-width:0}header label{display:flex;align-items:center;gap:4px;max-width:100%;min-width:0}header select{min-width:0}
figcaption{display:flex;gap:8px;align-items:center;flex-wrap:wrap;font-weight:600;padding:5px 0}small{font-weight:400}img{display:block;max-width:100%;height:auto;border:1px solid #d9dcdf;background:white;margin:auto}figure[data-device=mobile] img{max-width:min(100%,390px)}
details{margin:8px 0}pre{white-space:pre-wrap;font-size:12px;overflow-wrap:anywhere}@media(max-width:700px){main{grid-template-columns:minmax(0,1fr)}header{padding:10px;gap:6px}header label:first-of-type{flex-basis:100%}#screen{width:0;flex:1}}
</style><header><h1>Plane 画面比較</h1><label>画面 <select id="screen"></select></label><label>表示幅 <select id="device"><option value="desktop">1440 px</option><option value="mobile">390 px</option></select></label><button id="prev">前へ</button><button id="next">次へ</button></header><main></main>
<script>const data=${safe},screens=[...new Map(data.map(x=>[x.index,x.pattern])).entries()].sort((a,b)=>a[0]-b[0]);
const screen=document.querySelector('#screen'),device=document.querySelector('#device'),main=document.querySelector('main'),params=new URLSearchParams(location.hash.slice(1));
for(const [id,label] of screens)screen.add(new Option(String(id).padStart(2,'0')+'　'+label,id));
screen.value=params.get('screen')||(screens.find(([,name])=>name.endsWith('/issues'))||screens[0])[0];device.value=params.get('device')==='mobile'?'mobile':'desktop';
function render(){main.replaceChildren();location.replace('#'+new URLSearchParams({screen:screen.value,device:device.value}));for(const [client,title] of [['reference','元の Plane'],['native','Laravel / Svelte']]){
 const r=data.find(x=>x.client===client&&x.device===device.value&&x.index===Number(screen.value));if(!r)continue;
 const fig=document.createElement('figure'),cap=document.createElement('figcaption');fig.dataset.device=r.device;cap.textContent=title;fig.append(cap);
 if(r.image){const link=document.createElement('a'),img=new Image();link.href=r.image;link.target='_blank';img.src=r.image;img.alt=title+' '+r.pattern;link.append(img);fig.append(link)}
 const diagnostics=document.createElement('details'),summary=document.createElement('summary'),text=document.createElement('pre');
 summary.textContent='検証記録';text.textContent=JSON.stringify({HTTP:r.status,APIエラー:r.apiErrors,JavaScript例外:r.pageErrors,横はみ出し:r.overflow,撮影エラー:r.failure},null,2);diagnostics.append(summary,text);fig.append(diagnostics);main.append(fig);
 }document.querySelector('#prev').disabled=screen.selectedIndex<=0;document.querySelector('#next').disabled=screen.selectedIndex>=screens.length-1}
screen.onchange=device.onchange=render;document.querySelector('#prev').onclick=()=>{screen.selectedIndex--;render()};document.querySelector('#next').onclick=()=>{screen.selectedIndex++;render()};render()</script></html>`);
