<script lang="ts">
  import {apiRequest} from "../auth/client";
  import {t} from "../surface";
  let {path,current,canManage,saved}:{path:string;current?:string|null;canManage:boolean;saved:(id:string|null)=>void}=$props();
  type Point={id:string;value:string;key:number;description?:string};
  type Estimate={id:string;name:string;type:string;points:Point[]};
  let revision=$state(0),dialog:HTMLDialogElement,selected=$state<Estimate|null>(null),removing=$state(false);
  let name=$state(""),points=$state(""),type=$state("points"),failed=$state(false),busy=$state(false);
  const records=$derived.by(():Promise<Estimate[]>=>{void revision;return apiRequest("web",path+"estimates/")});
  function open(row:Estimate|null=null,remove=false) {
    selected=row;removing=remove;name=row?.name??"";type=row?.type??"points";
    points=row?.points.map(p=>p.value).join(", ")??"1, 2, 3, 5, 8";failed=false;dialog.showModal();
  }
  async function apply(e:SubmitEvent){
    e.preventDefault();if(busy)return;busy=true;failed=false;
    try{
      const api=path+"estimates/"+(selected?selected.id+"/":"");
      if(removing){
        await apiRequest("web",api,"DELETE");if(current===selected?.id)saved(null);
      } else {
        const values=points.split(",").map((v,i)=>({...(selected?.points[i]??{}),key:i+1,value:v.trim()}));
        const result=await apiRequest("web",api,selected?"PATCH":"POST",{estimate:{name,type},estimate_points:values});
        if(!selected&&!current)saved(result.id);
      }
      revision++;dialog.close();
    } catch {failed=true} finally {busy=false}
  }
</script>
{#await records}<p role="status">{t("loading")}</p>{:then estimates}
  {#if estimates.length}
    <div class="settings-row"><div><h2>{t("project_settings.estimates.title")}</h2><p>{t("project_settings.estimates.enable_description")}</p></div>
      <select aria-label={t("project_settings.estimates.label")} value={current??""} disabled={!canManage} onchange={e=>saved(e.currentTarget.value||null)}><option value="">{t("project_settings.estimates.no_estimate")}</option>{#each estimates as row}<option value={row.id}>{row.name}</option>{/each}</select></div>
    {#each estimates as row}<div class="settings-row"><div><b>{row.name}</b><p>{row.points.map(p=>p.value).join(" · ")}</p></div>
    {#if canManage}<div class="actions"><button class="secondary" onclick={()=>open(row)}>{t("edit")}</button><button class="secondary" onclick={()=>open(row,true)}>{t("delete")}</button></div>{/if}</div>{/each}
    {#if canManage}<button onclick={()=>open()}>{t("project_settings.estimates.new")}</button>{/if}
  {:else}<div class="catalog-empty"><h2>{t("project_settings.empty_state.estimates.title")}</h2><p>{t("project_settings.empty_state.estimates.description")}</p>{#if canManage}<button onclick={()=>open()}>{t("project_settings.empty_state.estimates.primary_button")}</button>{/if}</div>{/if}
{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}
<dialog class="member-dialog" bind:this={dialog}><header><h2>{removing?t("delete")+" · "+name:t(selected?"edit":"project_settings.estimates.new")}</h2><button class="secondary" aria-label={t("close")} onclick={()=>dialog.close()}>×</button></header>
<form onsubmit={apply}>{#if !removing}<label>{t("name")}<input required bind:value={name} maxlength="255"/></label>
<label>{t("project_settings.estimates.create.choose_estimate_system")}<select bind:value={type}><option value="points">{t("project_settings.estimates.label")}</option><option value="categories">{t("project_settings.estimates.create.custom")}</option></select></label>
<label>{t("project_settings.estimates.create.enter_estimate_point")}<input bind:value={points} required/></label>{/if}
{#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}<div class="actions"><button type="button" class="secondary" onclick={()=>dialog.close()}>{t("cancel")}</button><button disabled={busy}>{t(removing?"confirm":selected?"save_changes":"common.create")}</button></div></form></dialog>
