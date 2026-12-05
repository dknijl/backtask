<script lang="ts">
  import { highlightCode } from "../markdown/highlight";
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import ArchiveTabs from "../navigation/ArchiveTabs.svelte";
  import Comments from "./Comments.svelte";
  import IssuePeople from "./IssuePeople.svelte";
  import IssueVersionHistory from "./IssueVersionHistory.svelte";
  import IssueTable from "./IssueTable.svelte";
  import IssueStateBadge from "./IssueStateBadge.svelte";
  import IssuePriority from "./IssuePriority.svelte";
  import { issueDate, type WorkItem, type IssuePage, type IssueState, type IssueMember } from "./presentation";
  import ProjectEmpty from "../project/ProjectEmpty.svelte";
  // eslint-disable-next-line import/no-unassigned-import -- Vite emits this stylesheet for issue screens.
  import "../../css/issues.css";
  let {
    slug,
    project,
    projectName,
    identifier,
    issueId,
  }: { slug: string; project: string; projectName: string; identifier: string; issueId?: string } = $props();
  const projectPath = $derived("/" + encodeURIComponent(slug) + "/projects/" + project);
  const api = $derived("/api/workspaces" + projectPath),
    base = $derived(projectPath + "/archives/issues/");
  let cursor = $state(""),
    failed = $state(false),
    saving = $state(false),
    revision = $state(0);
  const data = $derived.by(async () => {
    void revision;
    const [content, states, members] = await Promise.all([
      apiRequest(
        "web",
        issueId
          ? api + "/issues/" + issueId + "/archive/"
          : api + "/archived-issues/?per_page=50" + (cursor ? "&cursor=" + encodeURIComponent(cursor) : "")
      ),
      apiRequest("web", api + "/states/") as Promise<IssueState[]>,
      apiRequest("web", api + "/members/") as Promise<IssueMember[]>,
    ]);
    return {
      item: issueId ? (content as WorkItem) : null,
      page: issueId ? null : (content as IssuePage),
      states,
      members,
    };
  });
  async function restore(id: string) {
    if (saving) return;
    saving = true;
    failed = false;
    try {
      await apiRequest("web", api + "/issues/" + id + "/archive/", "DELETE");
      location.assign(projectPath + "/issues/" + id + "/");
    } catch {
      failed = true;
    } finally {
      saving = false;
    }
  }
</script>
<svelte:head><title>{t("archives")} · {identifier} · Backtask</title></svelte:head>
<div class="issue-surface issue-archive">
  <header class="issue-project-bar"><nav aria-label={t("common.details")}><a data-plane-nav href={"/"+slug+"/projects/"}>{projectName}</a><span>›</span><a data-plane-nav href={projectPath+"/issues/"}>{t("work_items")}</a><span>›</span><a data-plane-nav href={base}>{t("archives")}</a></nav></header>
  {#if !issueId}<ArchiveTabs base={projectPath+"/"} current="issues"/>{/if}
  {#await data}<p role="status">{t("loading")}</p>
  {:then {item,page,states,members}}
    {#if item}
      <div class="archive-banner"><span>{t("issue.archive.banner_message")}</span><a data-plane-nav href={base}>{t("issue.archive.go_to_archives")}</a></div>
      <div class="issue-detail"><div class="issue-detail-head"><span class="issue-detail-key">{identifier}-{item.sequence_id}</span><button class="issue-minor" disabled={saving} onclick={()=>restore(item.id)}>{t("restore")}</button></div>
        <div class="issue-detail-grid"><div class="issue-discussion"><h1 class="issue-headline">{item.name}</h1>
        <div class="issue-quick-props"><IssueStateBadge state={states.find(s=>s.id===item.state_id)}/><IssuePriority priority={item.priority}/><IssuePeople ids={item.assignee_ids} {members}/></div>
        <div class="issue-description issue-prose" use:highlightCode>{@html item.description_display_html ?? ""}</div>
        <IssueVersionHistory versionPath={api+"/work-items/"+item.id+"/description-versions/"}/>
        <Comments path={api+"/issues/"+item.id+"/comments/"} history={api+"/issues/"+item.id+"/history/"} readOnly mayPost={false}/></div>
        <aside class="issue-props"><h2>{t("common.properties")}</h2><dl>
          <dt>{t("common.project")}</dt><dd>{projectName}</dd><dt>{t("state")}</dt><dd><IssueStateBadge state={states.find(s=>s.id===item.state_id)}/></dd>
          <dt>{t("priority")}</dt><dd><IssuePriority priority={item.priority}/></dd><dt>{t("assignees")}</dt><dd><IssuePeople ids={item.assignee_ids} {members}/></dd>
          <dt>{t("start_date")}</dt><dd>{issueDate(item.start_date,document.documentElement.lang)}</dd><dt>{t("due_date")}</dt><dd>{issueDate(item.target_date,document.documentElement.lang)}</dd>
          <dt>{t("archive")}</dt><dd>{issueDate(item.archived_at,document.documentElement.lang)}</dd></dl></aside></div>
      </div>
    {:else if page}
      <header class="issue-page-head"><div class="issue-heading"><h1>{t("archives")}</h1><span class="issue-count">{page.total_count ?? page.results.length}</span></div></header>
      {#if page.results.length}<IssueTable items={page.results} {identifier} {states} {members} href={row=>base+row.id+"/"} archived/>
      {:else}<ProjectEmpty kind="issues" archived/>{/if}
      <nav class="issue-pagination" aria-label={t("aria_labels.pagination.root")}>
        {#if page.prev_page_results}<button class="issue-minor" onclick={()=>cursor=page.prev_cursor}>{t("aria_labels.pagination.previous_page")}</button>{/if}
        {#if page.next_page_results}<button class="issue-minor" onclick={()=>cursor=page.next_cursor}>{t("aria_labels.pagination.next_page")}</button>{/if}
      </nav>
    {/if}
  {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button class="issue-minor" onclick={()=>revision++}>{t("common.retry")}</button>{/await}
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
</div>

<style>.archive-banner{display:flex;justify-content:space-between;align-items:center;gap:12px;padding:9px 18px;background:var(--bg-warning-subtle,#fff4c4);color:var(--txt-warning-primary,#735213);font-size:12px}.archive-banner a{color:inherit;flex:none}</style>
