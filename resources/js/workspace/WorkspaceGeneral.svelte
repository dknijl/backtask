<script lang="ts">
  import ModeSwitch from "../backtask/ModeSwitch.svelte";
  import LifecycleAction from "./LifecycleAction.svelte";
  import {untrack} from "svelte";
  import {apiRequest} from "../auth/client";
  import {t} from "../surface";
  let {row,manage,path,saved}:{row:{name:string;slug:string;organization_size?:string;timezone:string};manage:boolean;path:string;saved:()=>void}=$props();
  const initial=untrack(()=>row);
  let name=$state(initial.name),size=$state(initial.organization_size ?? ""),timezone=$state(initial.timezone);
  let busy=$state(false),failed=$state(false),status=$state("");
  const zones:Promise<{timezones:{value:string;label:string;utc_offset:string}[]}> = apiRequest("web","/api/timezones");
  async function save(e:SubmitEvent){
    e.preventDefault(); if(busy)return;busy=true;failed=false;status="";
    try {await apiRequest("web",path,"PATCH",{name,organization_size:size||null,timezone});saved();window.dispatchEvent(new Event("plane:projects-changed"));status=t("success")}
    catch{failed=true}finally{busy=false}
  }
</script>
<form class="workspace-general" onsubmit={save} aria-busy={busy}>
  <label>{t("workspace_settings.settings.general.name")}<input name="workspace_name" bind:value={name} maxlength="80" disabled={!manage||busy} required/></label>
  <label>{t("workspace_settings.settings.general.company_size")}<select bind:value={size} disabled={!manage||busy}><option value="">{t("workspace_creation.form.organization_size.placeholder")}</option>{#each ["Just myself","2-10","11-50","51-200","201-500","500+"] as n}<option value={n}>{n==="Just myself"?"1":n}</option>{/each}</select></label>
  <label>{t("workspace_settings.settings.general.url")}<input value={location.host+"/"+row.slug} readonly/></label>
  <label>{t("workspace_settings.settings.general.workspace_timezone")}<select bind:value={timezone} disabled={!manage||busy}>
    <option value={initial.timezone}>{initial.timezone}</option>{#await zones then options}{#each options.timezones.filter(z=>z.value!==initial.timezone) as z}<option value={z.value}>{z.label} ({z.utc_offset})</option>{/each}{:catch}{/await}</select></label>
  {#if manage}<button disabled={busy}>{t("workspace_settings.settings.general.update_workspace")}</button>{/if}
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{:else if status}<p role="status">{status}</p>{/if}
</form>

<ModeSwitch {path} {manage}/>
{#if manage}<LifecycleAction action="workspace" {path} name={row.name} after="/settings/profile/general/"/>{/if}
