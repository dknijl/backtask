<script lang="ts">
  import {getContext} from "svelte";
  import {apiRequest} from "../auth/client";
  import {bt} from "./text";
  import {t} from "../surface";
  import type {WorkItem} from "../issues/presentation";
  import type {NavProject} from "../navigation/project";
  let {item,base}:{item:WorkItem;base:string}=$props();
  const nav=getContext<{project:()=>NavProject|undefined;projects:()=>NavProject[]}>("plane-project-navigation");
  const targets=$derived((nav?.projects()??[]).filter(p=>p.id!==item.project_id && p.member_role===20));
  const api=$derived(base+"/issue-actions/"+item.id+"/");
  let dialog:HTMLDialogElement,kind=$state<"duplicate"|"move">("duplicate"),destination=$state(""),name=$state("");
  let busy=$state(false),error=$state(false),preview=$state<{source:string;destination:string;state:string;comments:number;files:number;token:string}>();
  function open(action:"duplicate"|"move"){kind=action;destination=targets[0]?.id??"";name=item.name;preview=undefined;error=false;dialog.showModal()}
  async function submit(){
    if(busy)return;busy=true;error=false;
    try{
      if(kind==="move"&&!preview){preview=await apiRequest("web",api+"move-preview/","POST",{destination});return}
      const result=await apiRequest("web",api+kind+"/","POST",kind==="move"?{destination,token:preview!.token}:{name});
      location.assign(result.url);
    }catch{error=true}finally{busy=false}
  }
</script>
{#if (nav?.project()?.member_role??0)>=15}<button class="issue-minor" onclick={()=>open("duplicate")}>{bt("duplicateIssue")}</button>{/if}
{#if nav?.project()?.member_role===20 && targets.length}<button class="issue-minor" onclick={()=>open("move")}>{bt("moveIssue")}</button>{/if}
<dialog bind:this={dialog} class="bt-transfer" aria-labelledby="bt-action-title" oncancel={e=>{if(busy)e.preventDefault()}}>
<h2 id="bt-action-title">{bt(kind==="duplicate"?"duplicateIssue":"moveIssue")}</h2>
{#if kind==="duplicate"}<p>{bt("copyScope")}</p><label>{t("title")}<input bind:value={name} maxlength="255"/></label>
{:else}<label>{bt("destination")}<select bind:value={destination} disabled={busy} onchange={()=>preview=undefined}>{#each targets as p}<option value={p.id}>{p.name}</option>{/each}</select></label>
{#if preview}<p>{preview.source} → {preview.destination}</p><dl><dt>{t("state")}</dt><dd>{preview.state}</dd><dt>{t("comments")}</dt><dd>{preview.comments}</dd><dt>{t("attachments")}</dt><dd>{preview.files}</dd></dl><p>{bt("moveScope")}</p>{/if}{/if}
{#if error}<p role="alert">{bt("moveError")}</p>{/if}
<footer><button disabled={busy} onclick={()=>dialog.close()}>{t("cancel")}</button><button class="issue-primary" disabled={busy || (kind==="duplicate"?!name.trim():!destination)} onclick={submit}>{kind==="move"&&!preview?t("preview"):t("confirm")}</button></footer></dialog>
<style>.bt-transfer{max-width:min(27rem,92vw);border:1px solid #abb2ba;border-radius:.6rem;padding:1.15rem;color:inherit}.bt-transfer::backdrop{background:#18203055}.bt-transfer label{display:grid;gap:.35rem}.bt-transfer dl{display:grid;grid-template-columns:1fr auto}.bt-transfer footer{display:flex;gap:.6rem;justify-content:flex-end;margin-top:1rem}</style>
