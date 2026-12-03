<script lang="ts">
  import { untrack } from "svelte";
  import { base } from "$app/paths";
  import { WEB_BASE_URL } from "@plane/constants";
  import { InstanceWorkspaceService } from "@plane/services";
  import { saveConfiguration } from "$lib/configuration";
  import { t } from "$lib/i18n";
  import type { PageProps } from "./$types";
  let { data }: PageProps = $props();
  let page = $state(untrack(() => data.workspaces));
  let rows = $state(untrack(() => data.workspaces.results));
  let restricted = $state(untrack(() => data.config.DISABLE_WORKSPACE_CREATION === "1"));
  let pending = $state(false);
  let message = $state("");
  async function toggle() {
    if (pending) return;
    pending = true;
    try {
      const saved = await saveConfiguration({ DISABLE_WORKSPACE_CREATION: restricted ? "0" : "1" });
      restricted = saved.DISABLE_WORKSPACE_CREATION === "1";
      message = t("instance_settings.saved");
    } catch {message = t("something_went_wrong_please_try_again");}
    finally {pending = false;}
  }
  async function more() {
    if (pending || !page.next_page_results || !page.next_cursor) return;
    pending = true;
    try {
      page = await new InstanceWorkspaceService().list(page.next_cursor);
      rows = [...rows, ...page.results];
      message = "";
    } catch {message = t("something_went_wrong_please_try_again");}
    finally {pending = false;}
  }
</script>
<svelte:head><title>{t("workspaces")} · Plane</title></svelte:head>
<h1 class="text-h5-semibold">{t("workspaces")}</h1>
<button type="button" role="switch" aria-checked={restricted} disabled={pending} onclick={toggle} class="rounded border border-strong px-3 py-2">
  {t("instance_settings.restrict")} · {t(restricted ? "common.enabled" : "common.disabled")}
</button>
<div><a class="text-accent-primary" href={base + "/workspace/create/"}>{t("create_workspace")}</a></div>
<ul class="divide-y divide-subtle">
  {#each rows as workspace (workspace.id)}
    <li class="py-3"><a class="font-medium text-accent-primary" href={WEB_BASE_URL + "/" + encodeURIComponent(workspace.slug)}>{workspace.name}</a>
      <span class="text-secondary"> /{workspace.slug} · {workspace.owner?.email ?? ""}</span>
    </li>
  {/each}
</ul>
{#if page.next_page_results}<button class="primary-action" disabled={pending} onclick={more}>{t("load_more")}</button>{/if}
<p role="status">{message}</p>
