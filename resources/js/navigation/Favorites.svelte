<script lang="ts">
  import { onMount } from "svelte";
  import { apiRequest } from "../auth/client";
  import { t, type Boot } from "../surface";
  import Icon from "./Icon.svelte";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  type Favorite = {
    id: string;
    project_id: string | null;
    entity_identifier: string | null;
    entity_type: string;
    entity_data: { name: string } | null;
    name: string | null;
    is_folder: boolean;
    sequence: number;
  };
  let { base, boot }: { base: string; boot: Boot } = $props();
  const path = $derived("/api/workspaces" + base + "/user-favorites/");
  let entries = $state<Favorite[]>([]),
    children = $state<Favorite[]>([]),
    folder = $state(""),
    busy = $state(false),
    failed = $state(false),
    ready = $state(false);
  let expanded = $state(false);
  let manager = $state(false),
    name = $state(""),
    edit = $state<Favorite | null>(null),
    confirm = $state<Favorite | null>(null);
  const current = $derived.by(() => {
    if (boot.issueId && boot.screen === "work-item") return { entity_type: "issue", entity_identifier: boot.issueId };
    if (boot.selectedIssueId) return { entity_type: "issue", entity_identifier: boot.selectedIssueId };
    if (boot.pageId) return { entity_type: "page", entity_identifier: boot.pageId };
    if (boot.groupId)
      return { entity_type: boot.screen === "cycles" ? "cycle" : "module", entity_identifier: boot.groupId };
    if (boot.viewId) return { entity_type: "view", entity_identifier: boot.viewId };
    return boot.projectId ? { entity_type: "project", entity_identifier: boot.projectId } : null;
  });
  const icon: Record<string, string> = {
    project: "Projects",
    cycle: "Cycles",
    module: "Module",
    issue: "WorkItems",
    page: "Pages",
    view: "Views",
  };
  function link(row: Favorite) {
    const prefix = row.project_id ? base + "/projects/" + row.project_id : base;
    if (row.entity_type === "project") return prefix + "/issues/";
    const section =
      row.entity_type === "view" && !row.project_id
        ? "workspace-views"
        : row.entity_type === "issue"
          ? "issues"
          : row.entity_type + "s";
    return prefix + "/" + section + "/" + row.entity_identifier + "/";
  }
  async function load() {
    failed = false;
    try {
      entries = await apiRequest("web", path);
      children = folder ? await apiRequest("web", path + folder + "/group/") : [];
      ready = true;
    } catch {
      failed = true;
    }
  }
  onMount(() => {
    expanded = localStorage.getItem("is_favorite_menu_open") === "true";
    void load();
  });
  async function change(method: string, id: string, body?: Record<string, unknown>) {
    if (busy) return;
    busy = true;
    failed = false;
    try {
      await apiRequest("web", path + (id ? id + "/" : ""), method, body);
      if (method === "DELETE" && id === folder) folder = "";
      name = "";
      edit = null;
      confirm = null;
      await load();
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
  export function openManager() {
    manager = true;
  }
  export function projectFavorite(id: string) {
    return [...entries,...children].find(row=>row.entity_type==="project" && row.entity_identifier===id);
  }
  export async function toggleProject(id: string) {
    const entry = projectFavorite(id);
    await change(entry ? "DELETE" : "POST", entry?.id ?? "", entry ? undefined : {entity_type:"project", project_id:id, entity_identifier:id});
    expanded = true;
    if (failed) manager = true;
  }
  async function openFolder(id: string) {
    folder = folder === id ? "" : id;
    await load();
  }
  const caption = (row: Favorite) =>
    row.name || row.entity_data?.name || t(row.entity_type === "folder" ? "new_folder" : "work_items");
</script>
{#if entries.length}
<details class="nav-group sidebar-favorites" bind:open={expanded} ontoggle={e=>localStorage.setItem("is_favorite_menu_open",String(e.currentTarget.open))}><summary>{t("favorites")}</summary>
  {#if entries.length}
    {#each entries as row (row.id)}
      {#if row.is_folder}
        <button class="side-link" type="button" aria-expanded={folder===row.id} onclick={()=>openFolder(row.id)}><Icon name="ChevronRight"/><span>{caption(row)}</span></button>
        {#if folder===row.id}<div class="project-tree">{#each children as child (child.id)}<a class="side-link" data-plane-nav href={link(child)}><Icon name={icon[child.entity_type]}/><span>{caption(child)}</span></a>{/each}</div>{/if}
      {:else}<a data-plane-nav class="side-link" href={link(row)}><Icon name={icon[row.entity_type]}/><span>{caption(row)}</span></a>{/if}
    {/each}
  {:else if ready}<p class="fav-empty">{t("no_favorites_yet")}</p>{/if}
  {#if current}<button type="button" class="side-link" disabled={busy||!ready} onclick={()=>current && change("POST","",{...current,project_id:boot.projectId??null,parent:folder||null})}><Icon name="Add"/>{t("add_to_favorites")}</button>{/if}
  <button class="side-link" aria-label={t("aria_labels.projects_sidebar.open_favorites_menu")} onclick={()=>manager=true}><Icon name="MoreHorizontal"/>{t("favorites")}</button>
  {#if failed && !manager}<button class="side-link" onclick={load}>{t("common.retry")}</button>{/if}
</details>
{/if}
{#if manager}
  <ProjectDialog title={t("favorites")} close={()=>{manager=false;edit=null;confirm=null;}}>
    <div class="sidebar-options">
      {#if current}<button class="side-link" type="button" disabled={busy||!ready} onclick={()=>current && change("POST","",{...current,project_id:boot.projectId??null,parent:folder||null})}><Icon name="Star"/>{t("add_to_favorites")}</button>{/if}
      {#if failed && !ready}<button class="side-link" onclick={load}>{t("common.retry")}</button>{/if}
      <form onsubmit={e=>{e.preventDefault();void change(edit?"PATCH":"POST",edit?.id??"",edit?{name}:{name,entity_type:"folder",is_folder:true});}}>
        <label>{t(edit?"rename_folder":"new_folder")}<input name="folder_name" maxlength="255" required bind:value={name}/></label>
        <button class="project-primary" disabled={busy||!name.trim()}>{t(edit?"save_changes":"create_folder")}</button>
      </form>
      {#each [...entries,...children] as row (row.id)}
        <div class="fav-manage"><span>{caption(row)}</span>
          {#if row.is_folder}<button onclick={()=>{edit=row;name=caption(row);}}>{t("edit")}</button><button onclick={()=>openFolder(row.id)}>{t("aria_labels.projects_sidebar.open_folder")}</button>
          {:else}<select aria-label={t("favorites")+" · "+caption(row)} value={children.some(c=>c.id===row.id)?folder:""} disabled={busy} onchange={e=>change("PATCH",row.id,{parent:e.currentTarget.value||null})}><option value="">{t("favorites")}</option>{#each entries.filter(e=>e.is_folder) as group}<option value={group.id}>{caption(group)}</option>{/each}</select>{/if}
          <button disabled={busy} onclick={()=>confirm=row}>{t("remove")}</button>
        </div>
      {/each}
      {#if confirm}<div class="fav-manage"><span>{caption(confirm)}</span><button onclick={()=>confirm=null}>{t("cancel")}</button><button disabled={busy} onclick={()=>confirm&&change("DELETE",confirm.id)}>{t("confirm")}</button></div>{/if}
      {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
    </div>
  </ProjectDialog>
{/if}
