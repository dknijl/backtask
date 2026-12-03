<script lang="ts">
  import {apiRequest} from "../auth/client";
  import {t} from "../surface";
  import {bt} from "./text";
  import {csvFields,guessField,mapCsv,parseCsv,type CsvField,type CsvRecord} from "./issue-csv";
  import {priorities,type IssueState,type WorkItem} from "../issues/presentation";
  let {base,items,filters,states,total,changed}:{base:string;items:WorkItem[];filters:URLSearchParams;states:IssueState[];total:number;changed:()=>void}=$props();
  type Row={position:number;issue_id:string|null;payload:CsvRecord;previous:CsvRecord|null;status:"ready"|"failed"|"applied";error:string|null};
  type Report={id:string;rows:Row[]};
  const api=$derived(base+"/issue-batches/");
  const storageKey=$derived("backtask.batch."+base);
  const captions:Record<CsvField,string>={name:"title",priority:"priority",state_id:"state",start_date:"start_date",target_date:"due_date"};
  let dialog:HTMLDialogElement;
  let kind=$state<"import"|"update">("import"),report=$state<Report>(),busy=$state(false),error=$state("");
  let rows=$state<string[][]>([]),mapping=$state<(CsvField|"")[]>([]),file=$state<File>(),encoding=$state("utf-8");
  let all=$state(false),selected=$state<string[]>([]),field=$state<CsvField>("priority"),value=$state("medium");
  let corrections=$state<Record<number,CsvRecord>>({}),dirty=$state(false);
  let savedId=$state("");
  $effect(()=>{savedId=sessionStorage.getItem(storageKey)||""});
  const changes=$derived(report?.rows.filter(row=>row.status==="ready" || corrections[row.position]).map(row=>row.position)??[]);
  function reset(){
    report=undefined; rows=[];mapping=[];file=undefined;all=false;selected=[];corrections={};error="";dirty=false;field="priority";value="medium";
  }
  function open(action:"import"|"update"){reset();kind=action;dialog.showModal()}
  function close(){if(!busy)dialog.close()}
  function complete(){if(dirty)changed()}
  async function read(fileInput:File|undefined){
    file=fileInput;rows=[];mapping=[];error="";
    if(!fileInput)return;
    try{if(fileInput.size>4*1024*1024)throw new Error();rows=parseCsv(new TextDecoder(encoding,{fatal:true}).decode(await fileInput.arrayBuffer()));mapping=rows[0].map(guessField)}
    catch{error=bt("badCsv")}
  }
  async function preview(){
    if(busy)return;busy=true;error="";
    try{
      const query=new URLSearchParams(filters);query.delete("cursor");query.delete("per_page");
      const params=kind==="import"?{kind,rows:mapCsv(rows,mapping,states)}:{kind,all_matching:all,ids:all?[]:selected,filters:Object.fromEntries(query),changes:{[field]:value||null}};
      report=await apiRequest("web",api,"POST",params);
      savedId=report!.id;sessionStorage.setItem(storageKey,savedId);
    }catch{error=bt("badPreview")}finally{busy=false}
  }
  async function resume(){
    reset();busy=true;dialog.showModal();
    try{report=await apiRequest("web",api+encodeURIComponent(savedId)+"/");kind=report!.rows.some(row=>row.previous)?"update":"import"}
    catch{error=t("something_went_wrong_please_try_again")}
    finally{busy=false}
  }
  async function apply(){
    if(busy||!report||!changes.length)return;busy=true;error="";
    try{report=await apiRequest("web",api+report.id+"/apply/","POST",{positions:changes,corrections});corrections={};dirty=true}
    catch{error=t("something_went_wrong_please_try_again")}finally{busy=false}
  }
  function correct(row:Row,key:CsvField,input:string){
    corrections={...corrections,[row.position]:{...(corrections[row.position]??row.payload),[key]:input}};
  }
  function display(key:string,val:unknown){
    if(key==="state_id")return states.find(state=>state.id===val)?.name??String(val??"");
    return key==="priority" && priorities.some(p=>p===val)?t(String(val)):String(val??"");
  }
</script>
<div class="bt-batches">
  <button class="issue-minor" onclick={()=>open("update")}>{bt("bulk")}</button>
  <button class="issue-minor" onclick={()=>open("import")}>{bt("csvImport")}</button>
  {#if savedId}<button class="issue-minor" onclick={resume}>{bt("lastBatch")}</button>{/if}
</div>
<dialog class="bt-batch-dialog" bind:this={dialog} oncancel={e=>{if(busy)e.preventDefault()}} onclose={complete} aria-labelledby="bt-batch-title">
  <header><h2 id="bt-batch-title">{bt(kind==="import"?"csvImport":"bulk")}</h2><button type="button" aria-label={t("close")} disabled={busy} onclick={close}>×</button></header>
  {#if error}<p role="alert">{error}</p>{/if}
  {#if !report}
    {#if kind==="import"}
      <div class="bt-batch-controls"><label>CSV<input type="file" accept=".csv,text/csv" onchange={e=>read(e.currentTarget.files?.[0])}/></label>
      <label>{bt("encoding")}<select bind:value={encoding} onchange={()=>read(file)}><option value="utf-8">UTF-8</option><option value="shift_jis">Shift_JIS</option></select></label>
      <a href={'data:text/csv;charset=utf-8,'+encodeURIComponent('\uFEFF件名,優先度,期限日\r\nデザインを確認する,高,2026-12-31\r\n')} download="issues.csv">{t("common.templates")} · CSV</a></div>
      {#if rows.length}<div class="bt-batch-controls">{#each rows[0] as caption,index}<label>{caption}<select bind:value={mapping[index]}><option value="">—</option>{#each csvFields as key}<option value={key}>{t(captions[key])}</option>{/each}</select></label>{/each}</div>{/if}
    {:else}
      <label><input type="checkbox" bind:checked={all}/>{bt("allMatching")} ({total})</label>
      {#if !all}<fieldset class="bt-targets"><legend>{bt("targets")}</legend>{#each items as item (item.id)}<label><input type="checkbox" bind:group={selected} value={item.id}/>{item.name}</label>{/each}</fieldset>{/if}
      <div class="bt-batch-controls"><label>{bt("changeField")}<select bind:value={field} onchange={e=>value=e.currentTarget.value==="priority"?"medium":e.currentTarget.value==="state_id"?(states[0]?.id??""):""}>{#each ["priority","state_id","start_date","target_date"] as key}<option value={key}>{t(captions[key as CsvField])}</option>{/each}</select></label>
      <label>{t(captions[field])}{#if field==="priority"}<select aria-label={t(captions[field])} bind:value={value}>{#each priorities as p}<option value={p}>{t(p)}</option>{/each}</select>{:else if field==="state_id"}<select aria-label={t(captions[field])} bind:value={value}>{#each states as s}<option value={s.id}>{s.name}</option>{/each}</select>{:else}<input type="date" bind:value/>{/if}</label></div>
    {/if}
    <footer><button disabled={busy||(kind==="import"?!rows.length:!all&&!selected.length)} onclick={preview}>{t("preview")}</button></footer>
  {:else}
    <p role="status">{bt("applied")} {report.rows.filter(r=>r.status==="applied").length} / {report.rows.length} · {t("error")} {report.rows.filter(r=>r.status==="failed").length}</p>
    <div class="bt-batch-scroll"><table><thead><tr><th>#</th><th>{t("title")}</th><th>{t("preview")}</th><th>{t("common.status")}</th></tr></thead><tbody>
    {#each report.rows as row (row.position)}
      <tr><th>{row.position}</th><td>{row.previous?.name??row.payload.name??"—"}</td><td>{#each Object.entries(row.payload) as [key,val]}
        <div>{t(captions[key as CsvField])} · {#if row.previous}{display(key,row.previous[key as CsvField])||"—"} → {/if}{display(key,val)}</div>{/each}
        {#if row.status==="failed" && row.error!=="version_conflict"}<details><summary>{t("edit")}</summary>{#each csvFields.filter(key=>key==="name"||Object.hasOwn(row.payload,key)) as key}
          <label>{t(captions[key])}<input value={corrections[row.position]?.[key]??row.payload[key]??""} oninput={e=>correct(row,key,e.currentTarget.value)}/></label>{/each}</details>{/if}
      </td><td>{row.status==="applied"?bt("applied"):row.status==="ready"?bt("pending"):t("error")}
        {#if row.error}<div>{row.error==="duplicate_row"?bt("duplicate"):row.error==="version_conflict"?bt("stale"):row.error==="invalid_or_unavailable"?bt("invalidRow"):row.error}</div>{/if}</td></tr>
    {/each}</tbody></table></div>
    <footer><button disabled={busy} onclick={close}>{t("close")}</button><button class="issue-primary" disabled={busy||!changes.length} onclick={apply}>{bt("applyRows")} ({changes.length})</button></footer>
  {/if}
</dialog>
<style>
.bt-batches,.bt-batch-controls,.bt-batch-dialog header,.bt-batch-dialog footer{display:flex;align-items:center;gap:.65rem;flex-wrap:wrap}.bt-batches{padding:.4rem 1rem}.bt-batch-dialog{color:var(--plane-text,#242832);background:var(--plane-surface,#fff);width:min(50rem,94vw);max-height:85vh;border:1px solid #bbc3cc;border-radius:.65rem;padding:1.2rem;box-sizing:border-box}.bt-batch-dialog::backdrop{background:#181d2c55}.bt-batch-dialog header{justify-content:space-between}.bt-batch-dialog h2{margin:0;font-size:1.15rem}.bt-batch-dialog label{display:flex;gap:.35rem;align-items:center}.bt-batch-controls{margin:1rem 0}.bt-batch-controls label,.bt-batch-scroll label{align-items:start;flex-direction:column}.bt-targets{display:grid;gap:.3rem;max-height:12rem;overflow:auto;margin:1rem 0}.bt-batch-scroll{overflow:auto}.bt-batch-scroll table{width:100%;border-collapse:collapse}.bt-batch-scroll :is(th,td){border-bottom:1px solid #bbc3cc66;text-align:start;padding:.45rem;vertical-align:top}.bt-batch-dialog footer{justify-content:flex-end;margin-top:1rem}.bt-batch-dialog button{cursor:pointer}.bt-batch-dialog button:disabled{opacity:.55}
</style>
