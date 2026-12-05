<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import "../../css/workspace-people.css";
  import ExportHistory from "./ExportHistory.svelte";
  import { exportProjects, exportRequest, type ExportFormat, type ExportProject } from "./exports";

  let { slug, role }: { slug: string; role: number } = $props();
  const base = $derived("/api/workspaces/" + encodeURIComponent(slug) + "/");
  const path = $derived(base + "export-issues/");
  const formats: ExportFormat[] = ["csv", "json", "xlsx"];
  let dialog = $state<HTMLDialogElement>();
  const initial = new URLSearchParams(location.search).get("provider") as ExportFormat;
  let provider = $state<ExportFormat>(formats.includes(initial) ? initial : "csv"),
    all = $state(true),
    selected = $state<string[]>([]),
    splitOverride = $state<boolean | undefined>();
  const multiple = $derived(splitOverride ?? (!all && selected.length > 1));
  let busy = $state(false),
    error = $state(false),
    revision = $state(0),
    projectsRevision = $state(0);
  const payload = $derived(exportRequest(provider, all, selected, multiple));
  const projects = $derived.by((): Promise<ExportProject[]> => {
    void projectsRevision;
    return role >= 15 ? apiRequest("web", base + "projects/").then(exportProjects) : Promise.resolve([]);
  });

  async function submit(event: SubmitEvent) {
    event.preventDefault();
    if (!payload || busy) return;
    error = false;
    busy = true;
    try {
      await apiRequest("web", path, "POST", payload);
      revision++;
      dialog?.close();
    } catch {
      error = true;
    } finally {
      busy = false;
    }
  }
</script>

<svelte:head><title>{t("workspace_settings.settings.exports.title")} · Backtask</title></svelte:head>
<div class="workspace-exports"><header class="export-heading"><div><h1>{t("workspace_settings.settings.exports.heading")}</h1>
<p>{t("workspace_settings.settings.exports.description")} <a href="https://docs.plane.so/core-concepts/export#export-data" target="_blank" rel="noopener noreferrer">{t("documentation")} ↗</a></p></div>
{#if role>=15}<button class="people-primary" data-export-open onclick={()=>dialog?.showModal()}>{t("export")}</button>{/if}</header>
{#if role<15}
  <p role="alert">{t("you_do_not_have_the_permission_to_access_this_page")}</p>
{:else}
  {#await projects}
    <p role="status">{t("loading")}</p>
  {:then rows}
    <dialog class="people-dialog" bind:this={dialog} aria-label={t("export")}><h2>{t("export")}</h2>
    {#if rows.length}
      <form onsubmit={submit} aria-busy={busy}>
        <div class="export-modal-row">
          <span>{t("workspace_settings.settings.exports.exporting_projects")}</span>
          <details class="export-project-picker" data-export-selection>
            <summary>{all ? "All projects" : rows.filter(row=>selected.includes(row.id)).map(row=>row.name).join(", ") || t("projects")}</summary>
            <fieldset class="export-options">
              <legend class="visually-hidden">{t("projects")}</legend>
              <label><input type="checkbox" name="all_projects" bind:checked={all}/>{t("workspace_analytics.all_projects")}</label>
              {#if !all}
                {#each rows as row (row.id)}
                  <label><input type="checkbox" name="project" value={row.id} bind:group={selected}/>{row.name}</label>
                {/each}
              {/if}
            </fieldset>
          </details>
        </div>
        <label class="export-modal-row">
          <span>{t("workspace_settings.settings.exports.format")}</span>
          <select name="provider" bind:value={provider}>
            {#each formats as format (format)}<option value={format}>{t("exporter."+format+".title")}</option>{/each}
          </select>
        </label>
        <details data-export-options class="export-advanced">
          <summary>{t("settings")}</summary>
          <label class="inline-control"><input type="checkbox" name="multiple" checked={multiple} onchange={e=>splitOverride=e.currentTarget.checked}/>{t("workspace_settings.settings.exports.export_separate_files")}</label>
        </details>
        {#if error}<p role="alert">{t("workspace_settings.settings.exports.modal.toasts.error.message")}</p>{/if}
        <div class="modal-actions"><button type="button" onclick={()=>dialog?.close()}>{t("cancel")}</button><button class="people-primary" type="submit" disabled={busy || !payload}>{t(busy ? "workspace_settings.settings.exports.exporting" : "export")}</button></div>
      </form>
    {:else}
      <p>{t("workspace_projects.empty_state.no_projects.title")}</p>
    {/if}
    </dialog>
    {#key revision}
      <ExportHistory {path} projects={new Map(rows.map(row=>[row.id,row.name]))} />
    {/key}
  {:catch}
    <p role="alert">{t("something_went_wrong_please_try_again")}</p>
    <button type="button" onclick={()=>projectsRevision++}>{t("common.retry")}</button>
  {/await}
{/if}

</div>
