<script lang="ts">
  import {apiRequest} from "../auth/client";
  import {t} from "../surface";
  type Manifest={source:string;pages:Record<string,unknown>[]};
  type Totals={pages:number;versions:number;attachments:number;images:number;links:number;failed:number};
  type Row={source_id:string;id:string;status:"planned"|"imported"|"existing"|"failed";warnings:string[];error?:string;mapping?:{attachments:Record<string,string>}};
  type Report={dry_run:boolean;totals:Totals;results:Row[]};
  let {base,path,changed}:{base:string;path:string;changed:()=>void}=$props();
  let manifest=$state<Manifest>(),report=$state<Report>(),busy=$state(false),failed=$state(false),confirm=$state(false);
  let retry=$state<string[]>([]),retrySource=$state("");
  const labels:Record<keyof Totals,string>={pages:"pages",versions:"version",attachments:"attachments",images:"instance_settings.images",links:"formatting_toolbar.link",failed:"error"};
  const status:Record<Row["status"],string>={planned:"preview",imported:"success",existing:"project.members_import.summary.stats.skipped",failed:"error"};
  function download(file:string,value:unknown){
    const url=URL.createObjectURL(new Blob([JSON.stringify(value,null,2)],{type:"application/json"})),a=document.createElement("a");
    a.href=url;a.download=file;a.click();setTimeout(()=>URL.revokeObjectURL(url),1000);
  }
  const sample={source:"backlog",pages:[{source_id:"home",title:"Wiki",body:"# Wiki\n[Guide](wiki:guide)",tags:[]},{source_id:"guide",parent_source_id:"home",title:"Guide",body:"## Guide",versions:[{title:"Guide",body:"Guide"}]}]};
  async function choose(file:File|undefined){
    if(busy)return;manifest=undefined;report=undefined;failed=false;confirm=false;if(!file)return;
    try{if(file.size>32*1024*1024)throw new Error();const parsed=JSON.parse(await file.text());
      if(!parsed||typeof parsed.source!=="string"||!Array.isArray(parsed.pages)||!parsed.pages.length)throw new Error();
      manifest={source:parsed.source,pages:parsed.pages};if(retrySource!==manifest.source){retry=[];retrySource=""}
    }catch{failed=true}}
  async function run(dry:boolean,onlyFailed=false){
    if(!manifest || busy)return;busy=true;failed=false;confirm=false;
    try{const next:Report=await apiRequest("web",base+"import/","POST",{...manifest,dry_run:dry,...(onlyFailed?{retry_only:retry}:{})});
      report=next;if(!dry){retrySource=manifest.source;retry=next.results.filter(row=>row.status==="failed").map(row=>row.source_id);changed()}
    }catch{failed=true}finally{busy=false}}
</script>
<section class="wiki-import">
  <h2>{t("common.import")}</h2>
  <label>JSON <input type="file" name="wiki_manifest" accept=".json,application/json" disabled={busy} onchange={e=>choose(e.currentTarget.files?.[0])}/></label>
  <div class="wiki-actions">
    <button onclick={()=>download("wiki-example.json",sample)}>{t("common.templates")} · JSON</button>
    {#if manifest}<button disabled={busy} onclick={()=>run(true)}>{t("preview")}</button>{/if}
    {#if manifest && report?.dry_run}<button disabled={busy} onclick={()=>confirm=true}>{t("common.import")}</button>{/if}
    {#if manifest && retry.length}<button disabled={busy} onclick={()=>run(false,true)}>{t("common.retry")} ({retry.length})</button>{/if}
  </div>
  {#if confirm}<div class="wiki-confirm">{manifest?.source} · {manifest?.pages.length} {t("pages")} <button class="project-primary" disabled={busy} onclick={()=>run(false)}>{t("confirm")}</button><button onclick={()=>confirm=false}>{t("cancel")}</button></div>{/if}
  {#if busy}<p role="status">{t("loading")}</p>{/if}{#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  {#if report}<article class="wiki-report" aria-live="polite"><h3>{t(report.dry_run?"preview":"common.import")} · {manifest?.source}</h3>
    <dl>{#each Object.entries(report.totals) as [key,value]}<div><dt>{t(labels[key as keyof Totals])}</dt><dd>{value}</dd></div>{/each}</dl>
    <div class="wiki-report-table"><table><thead><tr><th>Backlog ID</th><th>Wiki ID</th><th>{t("common.status")}</th><th>{t("warning")} / {t("error")}</th></tr></thead>
      <tbody>{#each report.results as row}<tr><td>{row.source_id}</td><td>{#if ["imported","existing"].includes(row.status)}<a href={path+row.id+"/"}>{row.id}</a>{:else}{row.id}{/if}
        {#if row.mapping && Object.keys(row.mapping.attachments).length}<details><summary>{t("attachments")}</summary>{#each Object.entries(row.mapping.attachments) as [from,to]}<div>{from} → {to}</div>{/each}</details>{/if}</td>
        <td>{t(status[row.status])}</td><td>{row.error??row.warnings.join(" · ")}</td></tr>{/each}</tbody></table></div>
    <button onclick={()=>download("wiki-import-report.json",report)}>{t("export")} · JSON</button>
  </article>{/if}
</section>
