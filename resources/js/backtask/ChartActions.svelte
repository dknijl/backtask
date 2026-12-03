<script lang="ts">
  import {apiRequest,ApiValidationError} from "../auth/client";
  import {t} from "../surface";
  import {bt} from "./text";
  import type {WorkItem} from "../issues/presentation";
  let {base,filters,items,gantt,mayWrite,changed}:{base:string;filters:URLSearchParams;items:WorkItem[];gantt:boolean;mayWrite:boolean;changed:()=>void}=$props();
  type Dates={start_date:string|null;target_date:string|null};
  let printDialog:HTMLDialogElement,printRows=$state<Record<string,string|null>[]>([]),printBusy=$state(false),printError=$state(false);
  async function printPreview(){
    if(printBusy)return;
    printRows=[];printError=false;printBusy=true;printDialog.showModal();
    try{printRows=(await apiRequest("web",exportBase+"print/?"+params)).rows}catch{printError=true}finally{printBusy=false}
  }
  let dialog:HTMLDialogElement,id=$state(""),start=$state(""),end=$state(""),comments=$state(false);
  let current=$state<Dates>({start_date:null,target_date:null}),original=$state<Dates>(),saved=$state(false),busy=$state(false),error=$state("");
  const params=$derived.by(()=>{const query=new URLSearchParams(filters);query.delete("cursor");query.delete("per_page");if(comments)query.set("comments","1");return query});
  const exportBase=$derived(base+"/backtask-chart/export/");
  function pick(selection:string){
    const item=items.find(row=>row.id===selection);
    if(!item)return;
    id=selection;current={start_date:item.start_date,target_date:item.target_date};original=undefined;
    start=current.start_date||"";end=current.target_date||"";error="";
  }
  function open(){pick(items[0]?.id??"");saved=false;dialog.showModal()}
  async function move(undo=false){
    if(busy)return;
    const requested=undo?original:{start_date:start||null,target_date:end||null};
    if(!requested)return;
    if(requested.start_date && requested.target_date && requested.start_date>requested.target_date){error=bt("dateOrder");return}
    busy=true;error="";
    try{
      const issue:WorkItem=await apiRequest("web",base+"/backtask-chart/"+id+"/","PATCH",{previous:current,changes:requested});
      original=undo?undefined:{...current};current={start_date:issue.start_date,target_date:issue.target_date};
      start=current.start_date||"";end=current.target_date||"";saved=true;
    }catch(reason){error=reason instanceof ApiValidationError && reason.message==="version_conflict"?bt("stale"):t("something_went_wrong_please_try_again")}
    finally{busy=false}
  }
</script>
<div class="bt-chart-actions">
  {#if gantt && mayWrite && items.length}<button class="issue-minor" onclick={open}>{bt("schedule")}</button>{/if}
  <details><summary>{bt("exportPrint")}</summary><div>
    <label><input type="checkbox" bind:checked={comments}/>{t("comments")}</label>
    <a download href={exportBase+"csv/?"+params}>CSV</a><a download href={exportBase+"xlsx/?"+params}>Excel</a>
    <button onclick={printPreview}>{bt("print")}</button>
  </div></details>
</div>
<dialog class="bt-print-preview" bind:this={printDialog} aria-label={bt("print")}>
  <header><h2>{bt("print")} · {bt("issues")} ({printRows.length})</h2><button onclick={()=>printDialog.close()}>{t("close")}</button><button disabled={printBusy||printError} onclick={()=>window.print()}>{bt("print")}</button></header>
  {#if printBusy}<p role="status">{t("loading")}</p>{:else if printError}<p role="alert">{t("something_went_wrong_please_try_again")}</p>
  {:else if printRows.length}<div><table><thead><tr>{#each Object.keys(printRows[0]) as key}<th>{key}</th>{/each}</tr></thead><tbody>{#each printRows as row}<tr>{#each Object.values(row) as cell}<td>{cell??"—"}</td>{/each}</tr>{/each}</tbody></table></div>
  {:else}<p>{bt("none")}</p>{/if}
</dialog>
<dialog bind:this={dialog} class="bt-schedule-dialog" aria-labelledby="bt-schedule-title" onclose={()=>{if(saved)changed()}} oncancel={e=>{if(busy)e.preventDefault()}}>
  <h2 id="bt-schedule-title">{bt("schedule")}</h2>
  <label>{bt("issues")}<select value={id} disabled={busy||saved} onchange={e=>pick(e.currentTarget.value)}>{#each items as item}<option value={item.id}>{item.name}</option>{/each}</select></label>
  <label>{t("start_date")}<input type="date" bind:value={start}/></label><label>{t("due_date")}<input type="date" bind:value={end}/></label>
  {#if error}<p role="alert">{error}</p>{:else if saved}<p role="status">{bt("applied")}</p>{/if}
  <footer><button disabled={busy} onclick={()=>dialog.close()}>{t("close")}</button>{#if original}<button disabled={busy} onclick={()=>move(true)}>{bt("undoDates")}</button>{/if}<button class="issue-primary" disabled={busy} onclick={()=>move()}>{t("save")}</button></footer>
</dialog>
<style>
.bt-chart-actions,.bt-chart-actions details>div,.bt-schedule-dialog footer{display:flex;gap:.8rem;align-items:center;flex-wrap:wrap}.bt-chart-actions{padding:.4rem 1rem}.bt-chart-actions summary{cursor:pointer}.bt-schedule-dialog{width:min(29rem,92vw);border:1px solid #aab4bf;border-radius:.6rem;padding:1.25rem;color:inherit}.bt-schedule-dialog label{display:grid;gap:.2rem;margin:.6rem 0}.bt-schedule-dialog footer{justify-content:flex-end;margin-top:1rem}.bt-schedule-dialog::backdrop{background:#18203055}
.bt-print-preview{max-width:95vw;max-height:90vh;color:inherit}.bt-print-preview>div{overflow:auto}.bt-print-preview table{min-width:min(720px,100vw);border-collapse:collapse}.bt-print-preview th,.bt-print-preview td{min-width:5em}.bt-print-preview td:nth-child(2){min-width:12em}.bt-print-preview header{display:flex;gap:1rem;align-items:center}.bt-print-preview :is(td,th){text-align:start;border-bottom:1px solid #aaa;padding:.35rem;white-space:pre-wrap}
@media print{.bt-chart-actions,.bt-print-preview button{display:none}.bt-print-preview[open]{position:absolute;inset:0 auto auto 0;padding:0;width:100%;height:auto;max-height:none;max-width:none;border:0;overflow:visible}.bt-print-preview>div{overflow:visible}.bt-print-preview::backdrop{background:white}.bt-print-preview tr{break-inside:avoid}:global(body:has(.bt-print-preview[open]) .plane-shell){overflow:visible;height:auto}:global(body:has(.bt-print-preview[open]) .plane-shell :not(:has(.bt-print-preview)):not(.bt-print-preview):not(.bt-print-preview *)){display:none}}
</style>
