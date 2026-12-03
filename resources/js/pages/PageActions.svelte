<script lang="ts">
  import { t } from "../surface";
  import { apiRequest, getCsrfToken } from "../auth/client";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  import { pageMarkdown } from "./markdown";
  let {
    row,
    path,
    root,
    slug,
    project,
    saved,
    refresh,
    openPane,
    pane,
    config,
    changePref,
    detail = true,
  }: {
    row: {
      id: string;
      name: string;
      access: number;
      archived_at?: string | null;
      is_locked: boolean;
      mayToggleLock: boolean;
      mayChangeAccess: boolean;
      mayDuplicate: boolean;
      mayArchive: boolean;
      canonicalReady?: boolean;
      mayWrite?: boolean;
    };
    detail?: boolean;
    path: string;
    root: string;
    slug: string;
    project: string;
    saved: boolean;
    refresh: () => void;
    openPane: (tab: string) => void;
    pane: string;
    config: Record<string, unknown>;
    changePref: (key: string, value: boolean) => void;
  } = $props();
  let open = $state(false),
    pdf = $state(false),
    deleteOpen = $state(false),
    working = $state(false),
    notice = $state(""),
    size = $state("A4"),
    orientation = $state("portrait"),
    menu: HTMLDetailsElement;
  const disabled = $derived(working || Boolean(row.mayWrite && !saved));
  function close() {
    menu.open = false;
  }
  function download(blob: Blob, name: string) {
    const link = document.createElement("a");
    link.href = URL.createObjectURL(blob);
    link.download = name.replace(/[\\/:*?"<>|]/gu, "_");
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(link.href), 1000);
  }
  async function perform(action: string) {
    if (working) return;
    working = true;
    notice = "";
    close();
    try {
      if (action === "copy") {
        await navigator.clipboard.writeText(new URL(root + row.id + "/", location.origin).href);
        notice = "common.link_copied";
        return;
      }
      if (action === "md" || action === "copy-md") {
        const current = await apiRequest("web", path);
        const value = pageMarkdown(current.name, current.description_json);
        if (action === "copy-md") {
          await navigator.clipboard.writeText(value);
          notice = "common.copied";
        } else download(new Blob([value], { type: "text/markdown;charset=utf-8" }), current.name + ".md");
      } else if (action === "pdf") {
        const response = await fetch("/live/pdf-export/", {
          method: "POST",
          headers: { "Content-Type": "application/json", "X-CSRF-TOKEN": await getCsrfToken("web") },
          body: JSON.stringify({
            workspaceSlug: slug,
            projectId: project,
            pageId: row.id,
            pageSize: size,
            pageOrientation: orientation,
          }),
          credentials: "same-origin",
        });
        if (!response.ok) throw new Error("Export failed");
        download(await response.blob(), row.name + ".pdf");
        pdf = false;
      } else if (action === "duplicate") {
        const copy = await apiRequest("web", path + "duplicate/", "POST");
        location.assign(root + encodeURIComponent(copy.id) + "/");
      } else if (action === "archive") {
        await apiRequest("web", path + "archive/", row.archived_at ? "DELETE" : "POST");
        refresh();
      } else if (action === "lock") {
        await apiRequest("web", path + "lock/", row.is_locked ? "DELETE" : "POST");
        refresh();
      } else if (action === "access") {
        await apiRequest("web", path + "access/", "POST", { access: row.access === 1 ? 0 : 1 });
        refresh();
      } else if (action === "delete") {
        await apiRequest("web", path, "DELETE");
        location.assign(root);
      }
    } catch {
      notice = "something_went_wrong_please_try_again";
    } finally {
      working = false;
    }
  }
</script>
<svelte:window onkeydown={e=>{if(e.key==="Escape" && open){close();menu.querySelector("summary")?.focus()}}}/>
<div class="page-actions">
 {#if detail}{#if row.is_locked}<span>{t("common.locked")}</span>{/if}
 <span>{t(row.access===1?"private":"public")}</span>
 <button class="page-pane-trigger" aria-label={t(pane?"page_navigation_pane.close_button":"page_navigation_pane.open_button")} aria-expanded={Boolean(pane)} onclick={()=>openPane(pane?"":"outline")}>☰</button>{/if}
 <details bind:this={menu} ontoggle={e=>open=e.currentTarget.open} onfocusout={e=>{if(e.relatedTarget&&!menu.contains(e.relatedTarget as Node))close()}}>
 <summary aria-expanded={open} aria-label={t("power_k.contextual_actions.page.title")}>···</summary>
 <div class="page-action-list">
  {#if detail}<button aria-pressed={Boolean(config.full_width)} onclick={()=>changePref("full_width",!config.full_width)}>{t("formatting_toolbar.full_width")}</button>
  {#if row.mayWrite}<button aria-pressed={config.sticky_toolbar!==false} onclick={()=>changePref("sticky_toolbar",config.sticky_toolbar===false)}>{t("formatting_toolbar.sticky_toolbar")}</button>{/if}
  <button onclick={()=>{close();openPane("version_history")}}>{t("page_navigation_pane.tabs.info.version_history.label")}</button>{/if}
  <a href={root+row.id+"/"} target="_blank" rel="noopener noreferrer">{t("common.actions.open_in_new_tab")}</a>
  {#if row.mayDuplicate && !row.archived_at}<button disabled={disabled} onclick={()=>perform("duplicate")}>{t("common.actions.make_a_copy")}</button>{/if}
  <button onclick={()=>perform("copy")}>{t("copy_link")}</button>
  {#if row.canonicalReady}<button disabled={disabled} onclick={()=>perform("copy-md")}>{t("common.actions.copy_markdown")}</button>
   <button disabled={disabled} onclick={()=>perform("md")}>{t("export")} · Markdown</button>{/if}
  <button disabled={disabled} onclick={()=>{close();pdf=true}}>{t("export")} · PDF</button>
  {#if row.mayChangeAccess && !row.archived_at}<button disabled={disabled} onclick={()=>perform("access")}>{t("power_k.contextual_actions.page."+ (row.access===1?"make_public":"make_private"))}</button>{/if}
  {#if row.mayToggleLock && !row.archived_at}<button disabled={disabled} onclick={()=>perform("lock")}>{t("power_k.contextual_actions.page."+ (row.is_locked?"unlock":"lock"))}</button>{/if}
  {#if row.mayArchive}<button disabled={disabled} onclick={()=>perform("archive")}>{t(row.archived_at?"restore":"archive")}</button>{/if}
  {#if row.mayArchive && row.archived_at}<button disabled={disabled} onclick={()=>{close();deleteOpen=true}}>{t("delete")}</button>{/if}
 </div></details>
 {#if notice}<span role="status">{t(notice)}</span>{/if}
</div>
{#if pdf}<ProjectDialog title={t("export")+" · PDF"} close={()=>pdf=false}>
 <form onsubmit={e=>{e.preventDefault();void perform("pdf")}}>
 <label>{t("formatting_toolbar.pageSize")}<select bind:value={size}>{#each ["A4","A3","A2","LETTER","LEGAL","TABLOID"] as option}<option>{option}</option>{/each}</select></label>
 <label>{t("formatting_toolbar.orientation")}<select bind:value={orientation}>{#each ["portrait","landscape"] as option}<option value={option}>{t("formatting_toolbar."+option)}</option>{/each}</select></label>
 {#if notice}<p role="alert">{t(notice)}</p>{/if}
 <button disabled={disabled}>{t("export")}</button></form></ProjectDialog>{/if}
{#if deleteOpen}<ProjectDialog title={t("delete")+" · "+row.name} close={()=>deleteOpen=false}><button disabled={working} onclick={()=>perform("delete")}>{t("delete")}</button></ProjectDialog>{/if}
