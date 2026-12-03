<script lang="ts">
  import {getContext} from "svelte";
  import {at} from "../backtask/attributes";
  const compatibility=getContext<()=>boolean>("backtask-enabled")??(()=>false);
  let template=$state("empty"),sourceProject=$state(""),settingsFile=$state<FileList>();
  import { onMount } from "svelte";
  import {t} from "../surface";
  import {apiRequest} from "../auth/client";
  import CoverGallery from "../assets/CoverGallery.svelte";
  import {AssetUpload} from "../assets/upload";
  import Icon from "../navigation/Icon.svelte";
  import ReactionPicker from "../space/ReactionPicker.svelte";
  import {reactionEmoji} from "../space/reaction-code";
  let {slug,close,changed}:{slug:string;close:()=>void;changed:()=>void}=$props();
  const base=$derived("/api/workspaces/"+encodeURIComponent(slug)+"/projects/");
  const candidates=$derived(compatibility()&&template==="clone"?apiRequest("web",base):undefined);
  const features=[["cycles","cycle_view"],["modules","module_view"],["views","issue_views_view"],["pages","page_view"],["intake","intake_view"]];
  let dialog=$state<HTMLDialogElement>(null!), gallery=$state<HTMLDialogElement>(null!), first=$state<HTMLInputElement>(null!);
  let name=$state(""),identifier=$state(""),manual=false,description=$state(""),network=$state(2),timezone=$state(Intl.DateTimeFormat().resolvedOptions().timeZone || "UTC");
  let emoji=$state(""),cover=$state(""),files=$state<FileList>(),preview=$state(""),pending:AssetUpload|undefined;
  let project=$state<{id:string;name:string;[key:string]:unknown}|null>(null),stage=$state<"details"|"features">("details");
  let busy=$state(false),failed=$state(false);
  const zones=apiRequest("web","/api/timezones") as Promise<{timezones:{value:string;label:string}[]}>;
  onMount(()=>{dialog.showModal();first.focus()});
  $effect(()=>{const file=files?.[0]; if(!file){preview="";return} const url=URL.createObjectURL(file);preview=url;return()=>URL.revokeObjectURL(url)});
  function chooseCover(url:string){cover=url;files=undefined;pending=undefined;gallery.close()}
  async function submit(e:SubmitEvent){
    e.preventDefault();if(busy)return;busy=true;failed=false;
    try{
      if(!project){
        const seed:Record<string,unknown>={};
        if(compatibility()){
          seed.backtask_template=template==="clone"||template==="file"?"settings":template;
          if(template==="clone")seed.source_project_id=sourceProject;
          if(template==="file"){const file=settingsFile?.[0];if(!file||file.size>2097152)throw new Error("Invalid settings file");seed.settings=JSON.parse(await file.text());}
        }
        project=await apiRequest("web",base,"POST",{...seed,name,identifier,description,network,timezone,cover_image:cover||null,...(emoji?{logo_props:{in_use:"emoji",emoji:{value:emoji}}}:{})});
        changed();
      }
      if(!project)throw new Error("Missing project");
      if(files?.[0]){
        pending??=new AssetUpload("/api/assets/v2/workspaces/"+encodeURIComponent(slug)+"/",{entity_type:"PROJECT_COVER",entity_identifier:project.id},files[0]);
        await pending.submit();changed();
      }
      stage="features";
    }catch{failed=true}finally{busy=false}
  }
  async function toggle(key:string,enabled:boolean){
    if(!project||busy)return;busy=true;failed=false;
    try{await apiRequest("web",base+project.id+"/","PATCH",{[key]:enabled});project={...project,[key]:enabled};changed()}catch{failed=true}finally{busy=false}
  }
</script>
<dialog class="member-dialog new-project" bind:this={dialog} aria-label={t("create_project")} onclose={close} oncancel={event=>{if(busy)event.preventDefault()}}>
  <header><h2>{t(stage==="features"?"common.features":"create_project")}</h2><button class="secondary" aria-label={t("close")} disabled={busy} onclick={()=>dialog.close()}><Icon name="Close"/></button></header>
  {#if stage==="details"}<form onsubmit={submit}>
    <div class="new-cover" class:blank={!preview&&!cover}>{#if preview||cover}<img src={preview||cover} alt=""/>{/if}<button type="button" class="secondary" onclick={()=>gallery.showModal()}>{t("change_cover")}</button></div>
    <div class="name-line"><span class="project-symbol" title={t("common.project")}><ReactionPicker label={t("formatting_toolbar.emoji")} trigger={emoji?reactionEmoji(emoji):"◈"} onSelect={code=>emoji=code}/></span>
      <label>{t("project_name")}<input bind:this={first} name="name" bind:value={name} required maxlength="255" disabled={!!project} oninput={e=>{if(!manual)identifier=e.currentTarget.value.toUpperCase().replace(/[^A-Z0-9]/gu,"").slice(0,10)}}/></label>
      <label>{t("project_id")}<input name="identifier" bind:value={identifier} required maxlength="12" disabled={!!project} oninput={()=>manual=true}/></label>
    </div>
    <label>{t("description")}<textarea rows="3" name="description" bind:value={description} disabled={!!project}></textarea></label>
    {#if compatibility()}<label>{at("seed")}<select name="project_template" bind:value={template} disabled={!!project}>
      <option value="empty">{at("emptyProject")}</option><option value="sample">{at("sample")}</option><option value="clone">{at("clone")}</option><option value="file">{at("fromFile")}</option></select></label>
      {#if template==="clone"}<label>{t("project")}<select required name="source_project_id" bind:value={sourceProject}><option value=""></option>{#await candidates then options}{#each (options??[]).filter((p:{member_role:number})=>p.member_role===20) as row}<option value={row.id}>{row.name}</option>{/each}{:catch}{/await}</select></label>{/if}
      {#if template==="file"}<label>{at("settingsFile")}<input type="file" required accept=".json,application/json" bind:files={settingsFile}/></label>{/if}
    {/if}
    <div class="fields"><label>{t("workspace_projects.network.label")}<select name="network" bind:value={network} disabled={!!project}><option value={0}>{t("workspace_projects.network.private.title")}</option><option value={2}>{t("workspace_projects.network.public.title")}</option></select></label>
    <label>{t("common.project_timezone")}<select name="timezone" bind:value={timezone} disabled={!!project}><option value={timezone}>{timezone}</option>{#await zones then result}{#each result.timezones.filter(z=>z.value!==timezone) as zone}<option value={zone.value}>{zone.label}</option>{/each}{:catch}{/await}</select></label></div>
    {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
    <footer><button class="secondary" type="button" disabled={busy} onclick={()=>dialog.close()}>{t("cancel")}</button><button type="submit" disabled={busy || !name.trim() || !identifier.trim()}>{t(project?"common.retry":"create_project")}</button></footer>
  </form>{:else if project}
    <div class="feature-list">{#each features as [kind,key]}
      <label><span><strong>{t("sidebar."+kind)}</strong><small>{t("project_settings.features."+kind+".toggle_description")}</small></span>
      <input type="checkbox" role="switch" name={key} checked={!!project[key]} disabled={busy} onchange={e=>toggle(key,e.currentTarget.checked)}/></label>
    {/each}</div>
    {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
    <footer><span>{project.name}</span><button class="secondary" disabled={busy} onclick={()=>dialog.close()}>{t("close")}</button><a data-plane-nav href={"/"+encodeURIComponent(slug)+"/projects/"+project.id+(compatibility()?"/home/":"/issues/")}>{t("open_project")}</a></footer>
  {/if}
</dialog>
<dialog class="member-dialog cover-gallery" bind:this={gallery} aria-label={t("change_cover")}>
  {#snippet upload()}<label>{t("change_cover")}<input type="file" accept="image/png,image/jpeg,image/webp,image/gif" bind:files onchange={()=>{pending=undefined;gallery.close()}}/></label>{/snippet}
  <CoverGallery select={chooseCover} {upload} close={()=>gallery.close()}/>
</dialog>
<style>
  .new-project{width:min(620px,calc(100vw - 24px));max-height:90dvh}.new-cover{height:105px;position:relative;overflow:hidden;border-radius:6px;background:var(--bg-layer-1)}.new-cover.blank{background:linear-gradient(112deg,#d7e4ed,#dde7dd 53%,#ebd9c5)}.new-cover img{width:100%;height:100%;object-fit:cover}.new-cover button{position:absolute;right:9px;bottom:9px}.name-line,.fields,footer,.feature-list label{display:flex;align-items:center;gap:12px}.name-line label{flex:2;min-width:0}.name-line label:last-child{flex:1}.project-symbol{display:flex;align-items:center;gap:4px}.fields label{flex:1;min-width:0}.new-project footer{justify-content:flex-end;border-top:1px solid var(--border-subtle);padding-top:12px}.new-project footer>span{margin-right:auto}.new-project footer a{background:var(--bg-accent-primary,#0269a1);color:white;padding:6px 12px;border-radius:5px;text-decoration:none}.feature-list label{justify-content:space-between;padding:13px 0;border-top:1px solid var(--border-subtle)}.feature-list small{display:block;color:var(--txt-secondary);margin-top:3px}.feature-list input{width:auto}.new-project :global(.emoji-popup){position:fixed}
  @media(max-width:500px){.fields{display:grid;gap:8px}.new-cover{height:75px}.name-line{flex-wrap:wrap}.name-line label:last-child{min-width:75px}}
</style>
