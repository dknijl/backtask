<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";

  type Workspace = { id: string; slug: string; name: string; logo_url?: string | null };
  function load(): Promise<Workspace[]> {
    return apiRequest("web", "/api/users/me/workspaces/");
  }
  let workspaces = $state(load());
</script>
<svelte:head><title>{t("workspaces")} · Backtask</title></svelte:head>
<h1>{t("workspaces")}</h1>
{#await workspaces}
  <p role="status">{t("loading")}</p>
{:then rows}
  {#if rows.length}
    <ul>{#each rows as row (row.id)}
      <li><a data-plane-nav href={"/" + encodeURIComponent(row.slug) + "/projects/"}>{#if row.logo_url}<img class="workspace-thumbnail" src={row.logo_url} alt="" width="24" height="24" referrerpolicy="no-referrer" />{/if}{row.name}</a></li>
    {/each}</ul>
  {:else}<p>{t("instance_workspaces.empty_state.title")}</p>{/if}
{:catch}
  <p role="alert">{t("something_went_wrong_please_try_again")}</p>
  <button type="button" onclick={() => workspaces = load()}>{t("common.retry")}</button>
{/await}
<a data-plane-nav href="/create-workspace">{t("create_workspace")}</a>
