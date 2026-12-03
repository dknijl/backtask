<script lang="ts">
  import { untrack } from "svelte";
  import { t } from "../surface";
  import { adminRequest, saveConfiguration, type Values } from "./configuration";

  let { config, base }: { config: Values; base: string } = $props();
  type Page = {
    results: Array<{ id: string; slug: string; name: string; owner: { email: string } | null }>;
    next_cursor: string;
    next_page_results: boolean;
  };
  let restricted = $state(untrack(() => config.DISABLE_WORKSPACE_CREATION === "1"));
  let saving = $state(false);
  let message = $state("");
  let loadingMore = $state(false);
  let result = $state(load());
  function load(cursor?: string): Promise<Page> {
    return adminRequest("/api/instances/workspaces/" + (cursor ? "?" + new URLSearchParams({ cursor }) : ""));
  }

  async function toggle() {
    if (saving) return;
    saving = true;
    message = "";
    try {
      const saved = await saveConfiguration({ DISABLE_WORKSPACE_CREATION: restricted ? "0" : "1" });
      restricted = saved.DISABLE_WORKSPACE_CREATION === "1";
      message = t("instance_settings.saved");
    } catch {
      message = t("something_went_wrong_please_try_again");
    } finally {
      saving = false;
    }
  }

  async function more(page: Page) {
    if (loadingMore) return;
    loadingMore = true;
    try {
      const next = await load(page.next_cursor);
      result = Promise.resolve({ ...next, results: [...page.results, ...next.results] });
    } catch {
      message = t("something_went_wrong_please_try_again");
    } finally {
      loadingMore = false;
    }
  }
</script>
<button class="rounded border border-strong px-3 py-2" role="switch" aria-checked={restricted} disabled={saving} onclick={toggle}>
  {t("instance_settings.restrict")} · {t(restricted ? "common.enabled" : "common.disabled")}
</button>
<div><a class="text-accent-primary" href={base + "/workspace/create/"}>{t("create_workspace")}</a></div>
{#await result}
  <p role="status">{t("loading")}</p>
{:then page}
  <ul class="divide-y divide-subtle">{#each page.results as workspace (workspace.id)}
    <li class="py-3"><a class="font-medium text-accent-primary" href={"/" + encodeURIComponent(workspace.slug) + "/"}>{workspace.name}</a> <span class="text-secondary">/{workspace.slug} · {workspace.owner?.email ?? ""}</span></li>
  {/each}</ul>
  {#if page.next_page_results}<button disabled={loadingMore} onclick={() => more(page)}>{t("load_more")}</button>{/if}
{:catch}
  <p role="alert">{t("something_went_wrong_please_try_again")}</p>
  <button onclick={() => result = load()}>{t("common.retry")}</button>
{/await}
<p role="status">{message}</p>
