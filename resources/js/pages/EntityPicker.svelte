<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  let {
    slug,
    project,
    embed,
    select,
    close,
  }: {
    slug: string;
    project: string;
    embed: boolean;
    select: (type: string, id: string, projectId: string) => void;
    close: () => void;
  } = $props();
  let query = $state("");
  type Choice = {
    id?: string;
    member__id?: string;
    member__display_name?: string;
    name?: string;
    project_id?: string;
    project__identifier?: string;
    sequence_id?: number;
  };
  const results = $derived(
    apiRequest(
      "web",
      "/api/workspaces/" +
        encodeURIComponent(slug) +
        "/entity-search/?" +
        new URLSearchParams({
          query_type: embed ? "issue" : "user_mention,issue,project,cycle,module,page",
          query,
          count: "6",
          project_id: project,
        })
    ) as Promise<Record<string, Choice[]>>
  );
  function choose(kind: string, row: Choice) {
    const id = row.id ?? row.member__id;
    if (id) select(kind, id, row.project_id ?? project);
  }
</script>
<ProjectDialog title={t(embed?"externalEmbedComponent.input_modal.embed":"mentions")} {close}>
 <input type="search" bind:value={query} placeholder={t("search")} aria-label={t("search")}/>
 {#await results}<p role="status">{t("loading")}</p>{:then data}
 <div class="page-picker-results">{#each Object.entries(data) as [type,rows]}
   {#if rows.length}<h3>{t(({user_mention:"members",issue:"work_items",project:"projects",cycle:"cycles",module:"modules",page:"pages"})[type]??type)}</h3>{/if}
   {#each rows as row (row.id??row.member__id)}<button type="button" onclick={()=>choose(type,row)}>{#if row.sequence_id}<small>{row.project__identifier}-{row.sequence_id} </small>{/if}{row.name??row.member__display_name}</button>{/each}
 {/each}</div>
 {#if !Object.values(data).some(items=>items.length)}<p>{t("common.search.no_results.title")}</p>{/if}
 {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}
</ProjectDialog>
