<script lang="ts">
  import ExportEmpty from "./ExportEmpty.svelte";
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import { exportDate, type ExportFormat } from "./exports";

  type ExportRow = {
    id: string;
    status: string;
    project: string[];
    provider: ExportFormat;
    url: string | null;
    created_at: string;
    initiated_by_detail: { display_name: string; avatar_url?: string | null };
  };
  type ExportPage = {
    results: ExportRow[];
    next_page_results: boolean;
    prev_page_results: boolean;
    total_pages: number;
  };
  let { path, projects }: { path: string; projects: Map<string, string> } = $props();
  const size = 10;
  let page = $state(0),
    refresh = $state(0),
    data = $state<ExportPage>(),
    error = $state(false),
    loading = $state(true);
  const statusText: Record<string, string> = {
    queued: "common.pending",
    processing: "common.processing",
    completed: "common.completed",
    failed: "workspace_settings.settings.exports.modal.toasts.error.title",
    expired: "workspace_settings.settings.api_tokens.expired",
  };

  $effect(() => {
    void refresh;
    const query = new URLSearchParams({ per_page: String(size), cursor: size + ":" + page + ":0" });
    let active = true,
      timer: ReturnType<typeof setTimeout>;
    loading = true;
    error = false;
    const endpoint = path + "?" + query;
    async function load() {
      try {
        const response: ExportPage = await apiRequest("web", endpoint);
        if (!active) return;
        data = response;
        if (response.results.some((row) => row.status === "queued" || row.status === "processing")) {
          timer = setTimeout(() => refresh++, 1800);
        }
      } catch {
        if (active) {
          data = undefined;
          error = true;
        }
      } finally {
        if (active) loading = false;
      }
    }
    void load();
    return () => {
      active = false;
      clearTimeout(timer);
    };
  });

  function creationDate(value: string) {
    return (
      exportDate(value)?.toLocaleDateString("en-US", { year: "numeric", month: "short", day: "2-digit" }) ?? value
    );
  }
</script>

<section class="export-history" aria-busy={loading}><header>
  <h2>{t("workspace_settings.settings.exports.previous_exports")}</h2>
  <button type="button" class="secondary" disabled={loading} onclick={()=>refresh++}>{t("refresh_status")}</button></header>
  {#if error}
    <p role="alert">{t("something_went_wrong_please_try_again")}</p>
  {:else if !data}
    <p role="status">{t("loading")}</p>
  {:else if !data.results.length}
    <div class="export-empty"><ExportEmpty/><strong>{t("settings_empty_state.exports.title")}</strong><p>{t("settings_empty_state.exports.description")}</p></div>
  {:else}
    <div class="export-results"><table><thead><tr>
      <th>Exported By</th><th>Exported On</th><th>Projects</th><th>{t("workspace_settings.settings.exports.format")}</th><th>{t("common.status")}</th><th>{t("page_navigation_pane.tabs.assets.download_button")}</th>
    </tr></thead><tbody>
      {#each data.results as row (row.id)}
        <tr data-export-id={row.id}>
          <td><span class="people-avatar">{#if row.initiated_by_detail.avatar_url}<img src={row.initiated_by_detail.avatar_url} alt=""/>{:else}{row.initiated_by_detail.display_name.slice(0,1).toUpperCase()}{/if}</span>{row.initiated_by_detail.display_name}</td>
          <td><time datetime={row.created_at}>{creationDate(row.created_at)}</time></td>
          <td title={row.project.map(id=>projects.get(id)).filter(Boolean).join(", ")}>{row.project.length ? row.project.length+" project(s)" : "All projects"}</td>
          <td><strong>{t("exporter."+row.provider+".title")}</strong></td>
          <td>{t(statusText[row.status] ?? "common.pending")}</td>
          <td>{#if row.status==="completed" && row.url}<a href={row.url} download>{t("page_navigation_pane.tabs.assets.download_button")}</a>{:else}—{/if}</td>
        </tr>
      {/each}
    </tbody></table></div>
    {#if data.total_pages>1}
      <nav class="actions" aria-label={t("aria_labels.pagination.root")}>
        <button type="button" class="secondary" disabled={loading || !data.prev_page_results} onclick={()=>page--}>{t("aria_labels.pagination.previous_page")}</button>
        <span>{page+1} / {data.total_pages}</span>
        <button type="button" class="secondary" disabled={loading || !data.next_page_results} onclick={()=>page++}>{t("aria_labels.pagination.next_page")}</button>
      </nav>
    {/if}
  {/if}
</section>
