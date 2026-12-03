<script lang="ts">
  import { untrack } from "svelte";
  import { apiRequest } from "../auth/client";
  import CoverGallery from "../assets/CoverGallery.svelte";
  import { AssetUpload } from "../assets/upload";
  import { projectEmoji, type Logo } from "../navigation/project";
  import { t } from "../surface";

  type Project={id:string;name:string;description:string;identifier:string;timezone:string;network:number;logo_props?:Logo;cover_image_url?:string};
  let {path,project,saved,slug,editable}:{path:string;project:Project;saved:()=>void;slug:string;editable:boolean}=$props();
  const initial=untrack(()=>project);
  let name=$state(initial.name), description=$state(initial.description??""), identifier=$state(initial.identifier);
  let timezone=$state(initial.timezone),network=$state(initial.network),emoji=$state(projectEmoji(initial.logo_props));
  let busy=$state(false),failed=$state(false),updated=$state(false),files=$state<FileList>(),upload:AssetUpload|undefined;
  let coverDialog=$state<HTMLDialogElement>(null!),cover=$state(initial.cover_image_url??"");
  function selectCover(url:string){cover=url;files=undefined;upload=undefined;coverDialog.close()}
  const zones:Promise<{timezones:{value:string;label:string}[]}> = apiRequest("web","/api/timezones");
  async function save(e:SubmitEvent){
    e.preventDefault();if(busy || !editable)return;busy=true;failed=false;updated=false;
    try {
      const changes:Record<string,unknown>={};
      for (const [key,value] of Object.entries({name,description,identifier,timezone,network})) {
        if(value!==initial[key as keyof Project]) changes[key]=value;
      }
      if(cover!==(initial.cover_image_url??""))changes.cover_image=cover;
      if(emoji!==projectEmoji(initial.logo_props)) changes.logo_props={in_use:"emoji",emoji:{value:String(emoji.codePointAt(0))}};
      if(Object.keys(changes).length) await apiRequest("web",path,"PATCH",changes);
      if(files?.[0]) {
        upload ??= new AssetUpload("/api/assets/v2/workspaces/"+encodeURIComponent(slug)+"/",{entity_type:"PROJECT_COVER",entity_identifier:project.id},files[0]);
        await upload.submit();
      }
      updated=true;saved();
    } catch {failed=true} finally {busy=false}
  }
</script>
<form class="project-general-form" onsubmit={save} aria-busy={busy}>
  <div class="project-settings-cover">
    {#if cover}<img src={cover} alt="" referrerpolicy="no-referrer"/>{/if}
    <div class="project-cover-caption">
      {#if editable}<select class="project-emoji" aria-label={t("projects")} bind:value={emoji}><option value={emoji}>{emoji || "▧"}</option>{#each ["📐","📁","☀","🚀","📊","💡","🔧","🌱","🎨"].filter(v=>v!==emoji) as icon}<option value={icon}>{icon}</option>{/each}</select>{:else}<span>{emoji}</span>{/if}
      <span><b>{project.name}</b><small>{t(network===2?"workspace_projects.network.public.title":"workspace_projects.network.private.title")}</small></span>
      {#if editable}<button class="cover-change" type="button" onclick={()=>coverDialog.showModal()}>{t("change_cover")}</button>{/if}
    </div>
  </div>
  <fieldset disabled={!editable || busy} class="project-settings-fields"><label>{t("project_name")}<input name="project_name" required maxlength="255" bind:value={name}/></label>
  <label>{t("description")}<textarea name="description" rows="3" bind:value={description} placeholder={t("project_description_placeholder")}></textarea></label>
  <div class="project-field-pair"><label>{t("project_id")}<input name="identifier" maxlength="12" required bind:value={identifier}/></label>
  <label>{t("workspace_projects.network.label")}<select name="project_network" bind:value={network}><option value={0}>{t("workspace_projects.network.private.title")}</option><option value={2}>{t("workspace_projects.network.public.title")}</option></select></label></div>
  <label>{t("common.project_timezone")}<select name="timezone" bind:value={timezone}><option value={initial.timezone}>{initial.timezone}</option>{#await zones then options}{#each options.timezones.filter(z=>z.value!==initial.timezone) as z}<option value={z.value}>{z.label}</option>{/each}{:catch}{/await}</select></label>
  {#if editable}<button disabled={busy}>{t(busy?"saving":"save_changes")}</button>{/if}
  </fieldset>
  {#if failed}<p role="alert">{t("project_settings.general.toast.error")}</p>{:else if updated}<p role="status">{t("project_settings.general.toast.success")}</p>{/if}
</form>

{#if editable}<dialog class="member-dialog cover-gallery" aria-label={t("change_cover")} bind:this={coverDialog}>
  {#snippet uploadCover()}<label>{t("change_cover")}<input type="file" name="project_cover" accept="image/png,image/jpeg,image/webp,image/gif" bind:files onchange={()=>{upload=undefined;updated=false;cover=initial.cover_image_url??"";coverDialog.close()}}/></label>{/snippet}
  <CoverGallery select={selectCover} upload={uploadCover} close={()=>coverDialog.close()}/>
</dialog>{/if}
