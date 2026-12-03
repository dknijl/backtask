<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import IssueList from "../issues/IssueList.svelte";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  import type { WorkItem, IssueState, IssueMember, IssueLabel } from "../issues/presentation";
  let {
    path,
    projectIssues,
    slug,
    identifier,
    mayWrite, allowCreate=true,
    changed,
  }: { path: string; projectIssues: string; slug: string; identifier: string; mayWrite: boolean; allowCreate?:boolean; changed:()=>void } = $props();
  const base = $derived(projectIssues.slice(0,-"/issues/".length));
  const metadata = $derived(Promise.all([
    apiRequest("web",base+"/states/") as Promise<IssueState[]>,
    apiRequest("web",base+"/members/") as Promise<IssueMember[]>,
    apiRequest("web",base+"/issue-labels/") as Promise<IssueLabel[]>,
  ]));
  type Page = {
    results: WorkItem[];
    next_cursor: string;
    prev_cursor: string;
    next_page_results: boolean;
    prev_page_results: boolean;
  };
  let revision = $state(0),
    cursor = $state(""),
    open = $state(false);
  let search = $state(""),
    query = $state(""),
    searchCursor = $state("");
  let busy = $state(false),
    failed = $state(false);
  function list(endpoint: string, pageCursor: string, searchTerm = ""): Promise<Page> {
    const params = new URLSearchParams({ per_page: "50" });
    if (pageCursor) params.set("cursor", pageCursor);
    if (searchTerm) params.set("issue_search", searchTerm);
    return apiRequest("web", endpoint + "?" + params);
  }
  const assigned = $derived.by(() => {
    void revision;
    return list(path, cursor);
  });
  const candidates = $derived(open ? list(projectIssues, searchCursor, query) : undefined);
  async function change(id: string, remove: boolean) {
    if (busy) return;
    busy = true;
    failed = false;
    try {
      if (remove) await apiRequest("web", path + encodeURIComponent(id) + "/", "DELETE");
      else await apiRequest("web", path, "POST", { issues: [id] });
      cursor = "";
      revision++;
      open = false;
      changed();
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
</script>
{#await assigned}<p role="status">{t("loading")}</p>
{:then page}
  {#await metadata then [states,members,labels]}
    <IssueList {allowCreate} items={page.results} {states} {members} {labels} {base} {identifier} {mayWrite} byState={false} properties={{}} cycles={false} modules={false}
      create={()=>open=true} changed={()=>revision++} unassign={id=>change(id,true)} href={item=>"/"+encodeURIComponent(slug)+"/browse/"+encodeURIComponent(identifier+"-"+item.sequence_id)+"/"}/>
  {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}
  {#if page.prev_page_results}<button onclick={() => cursor=page.prev_cursor}>{t("common.back")}</button>{/if}
  {#if page.next_page_results}<button onclick={() => cursor=page.next_cursor}>{t("next")}</button>{/if}
{:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>
  <button onclick={() => revision++}>{t("common.retry")}</button>
{/await}
{#if mayWrite}
  {#if candidates}
    <ProjectDialog title={t("add_work_item")} close={()=>open=false}>
    <form role="search" onsubmit={event => {event.preventDefault(); query=search; searchCursor="";}}>
      <label>{t("search")} <input name="issue_search" type="search" bind:value={search} /></label><button>{t("search")}</button>
    </form>
    {#await candidates}<p role="status">{t("loading")}</p>
    {:then page}
      <ul>{#each page.results as row (row.id)}<li><button type="button" disabled={busy} onclick={() => change(row.id,false)}>{identifier}-{row.sequence_id} · {row.name}</button></li>{/each}</ul>
      {#if page.prev_page_results}<button onclick={() => searchCursor=page.prev_cursor}>{t("common.back")}</button>{/if}
      {#if page.next_page_results}<button onclick={() => searchCursor=page.next_cursor}>{t("next")}</button>{/if}
    {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}
    </ProjectDialog>
  {/if}
{/if}
{#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
