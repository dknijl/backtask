<script lang="ts">
  import {apiRequest} from "../auth/client";
  import {t} from "../surface";
  import {bt} from "./text";
  import {label} from "./files";
  let {base,identifier,changed}:{base:string;identifier:string;changed:()=>void}=$props();
  type Removed={id:string;name:string;sequence_id:number;deleted_at:string;recoverable_until:string;may_restore:boolean};
  let dialog:HTMLDialogElement,rows=$state<Removed[]>([]),error=$state(false),busy=$state(false),modified=false;
  const api=$derived(base+"/issue-actions/");
  async function open(){dialog.showModal();busy=true;error=false;modified=false;rows=[];try{rows=await apiRequest("web",api+"trash/")}catch{error=true}finally{busy=false}}
  async function restore(id:string){if(busy)return;busy=true;error=false;try{await apiRequest("web",api+id+"/restore/","POST");rows=rows.filter(r=>r.id!==id);modified=true}catch{error=true}finally{busy=false}}
</script>
<button class="issue-minor" onclick={open}>{bt("trash")}</button>
<dialog bind:this={dialog} class="bt-trash" aria-labelledby="bt-trash-title" onclose={()=>{if(modified)changed()}}><h2 id="bt-trash-title">{bt("trash")}</h2>
{#if error}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
{#each rows as row}<p>{identifier}-{row.sequence_id} · {row.name}
  {#if row.may_restore}<small>{label("復元期限","Restore by")} {new Date(row.recoverable_until).toLocaleString(document.documentElement.lang)}</small>
  <button disabled={busy} onclick={()=>restore(row.id)}>{bt("restoreIssue")}</button>
  {:else}<small>{label("復元期限を過ぎています","Recovery period ended")}</small>{/if}</p>{:else}{#if !busy}<p>{bt("none")}</p>{/if}{/each}
<button disabled={busy} onclick={()=>dialog.close()}>{t("close")}</button></dialog>
<style>.bt-trash{max-width:min(35rem,92vw);border:1px solid #abb2ba;border-radius:.6rem;padding:1rem;color:inherit}.bt-trash::backdrop{background:#18203055}</style>
