<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t, type Boot } from "../surface";
  import ProjectSettings from "../workspace/ProjectSettings.svelte";
  import Publication from "../workspace/Publication.svelte";
  import LifecycleAction from "../workspace/LifecycleAction.svelte";
  import WorkspacePreferences from "../backtask/WorkspacePreferences.svelte";
  import Estimates from "./Estimates.svelte";
  let {boot}:{boot:Boot}=$props();
  const path=$derived("/api/workspaces/" + encodeURIComponent(boot.workspaceSlug!) + "/projects/" + boot.projectId + "/");
  const features:Record<string,string>={cycles:"cycle_view",modules:"module_view",views:"issue_views_view",pages:"page_view",intake:"intake_view"};
  const key=$derived("project_settings.features." + boot.section);
  const heading=$derived(boot.screen==="project-feature" ? key+".title" : boot.screen==="automations" ? "project_settings.automations.heading" : boot.screen==="estimates" ? "project_settings.estimates.heading" : "general_settings");
  let revision=$state(0), busy=$state(false), message=$state("");
  const data=$derived.by(()=>{void revision;return apiRequest("web",path)});
  async function save(field:string,value:number|boolean|string|null){
    if(busy)return;
    message="";busy=true;
    try {await apiRequest("web",path,"PATCH",{[field]:value}); revision++;window.dispatchEvent(new Event("plane:projects-changed"));}
    catch{message=t("something_went_wrong_please_try_again")}finally{busy=false}
  }
</script>
<svelte:head><title>{t(heading)} · Backtask</title></svelte:head>
<div class="settings-panel">{#if boot.screen!=="project-settings"}<h1>{t(heading)}</h1>{/if}
{#if boot.screen==="project-feature"}<p>{t(key+".description")}</p>{:else if boot.screen==="automations"}<p>{t("project_settings.automations.description")}</p>{:else if boot.screen==="estimates"}<p>{t("project_settings.estimates.description")}</p>{/if}
{#await data}<p role="status">{t("loading")}</p>{:then project}
  {#if boot.screen==="project-feature" && boot.section}
    <div class="settings-row"><div><h2>{t(key+".toggle_title")}</h2><p>{t(key+".toggle_description")}</p></div>
      <button type="button" role="switch" class="settings-switch" aria-label={t(key+".toggle_title")} aria-checked={!!project[features[boot.section]]} disabled={!boot.mayWrite || busy} onclick={()=>save(features[boot.section!],!project[features[boot.section!]])}></button></div>
  {:else if boot.screen==="automations"}
    {#each [["auto-archive","archive_in"],["auto-close","close_in"]] as [automation,field]}
      <div class="settings-row"><div><h2>{t("project_settings.automations."+automation+".title")}</h2><p>{t("project_settings.automations."+automation+".description")}</p></div>
        <select aria-label={t("project_settings.automations."+automation+".duration")} disabled={!boot.mayWrite || busy} value={project[field]} onchange={e=>save(field,Number(e.currentTarget.value))}><option value={0}>{t("none")}</option>{#each [1,2,3,6,9,12] as months}<option value={months}>{new Intl.NumberFormat(document.documentElement.lang,{style:"unit",unit:"month",unitDisplay:"long"}).format(months)}</option>{/each}</select></div>
    {/each}
  {:else if boot.screen==="estimates"}<Estimates {path} current={project.estimate} canManage={boot.mayWrite ?? false} saved={(id)=>save("estimate",id)}/>
  {:else}
    <ProjectSettings {path} {project} slug={boot.workspaceSlug!} editable={!!boot.mayWrite} saved={()=>{revision++;window.dispatchEvent(new Event("plane:projects-changed"))}}/>
    {#if boot.backtask}<WorkspacePreferences {path} project manage={Boolean(boot.mayWrite)}/>{/if}
    {#if boot.mayWrite}
      <Publication slug={boot.workspaceSlug!} projectId={boot.projectId!} spacePath={boot.spacePath ?? "/spaces"}/>
      <LifecycleAction impactPath={boot.backtask ? path+"lifecycle-impact/" : undefined} name={project.name} action="archive" path={path+"archive/"} after={"/"+boot.workspaceSlug+"/projects/archives/"}/>
      <LifecycleAction impactPath={boot.backtask ? path+"lifecycle-impact/" : undefined} name={project.name} action="project" {path} after={"/"+boot.workspaceSlug+"/projects/"}/>
    {/if}
  {/if}
{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}
{#if message}<p role="alert">{message}</p>{/if}
</div>
