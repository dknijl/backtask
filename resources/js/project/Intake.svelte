<script lang="ts">
  import { highlightCode } from "../markdown/highlight";
  import { apiRequest } from "../auth/client";
  import { t, type Boot } from "../surface";
  import emptyIntake from "../../images/inbox.svg?url";
  import Icon from "../navigation/Icon.svelte";
  import IssueVersionHistory from "../issues/IssueVersionHistory.svelte";
  import Attachments from "../issues/Attachments.svelte";
  import Comments from "../issues/Comments.svelte";
  import Reactions from "../issues/Reactions.svelte";
  import IssuePriority from "../issues/IssuePriority.svelte";
  import { priorities, issueDate } from "../issues/presentation";
  import RichEditor from "../issues/RichEditor.svelte";
  import { supportsHtml } from "../issues/rich-text";
  import ProjectDialog from "./ProjectDialog.svelte";

  let { boot }: { boot: Boot } = $props();
  type Row = { created_by: string; created_at: string; status: number; snoozed_till: string | null; issue: {
    id: string; sequence_id: number; name: string; priority: string; description_html: string; description_display_html: string; can_edit_description: boolean
  }};
  type List = { results: Row[]; next_cursor: string; prev_cursor: string; next_page_results: boolean; prev_page_results: boolean };
  type Tab = "open" | "closed";
  type Action = "create" | "edit" | "delete" | "snooze" | "duplicate" | "decline";
  const base = $derived("/api/workspaces/" + encodeURIComponent(boot.workspaceSlug!));
  const path = $derived(base + "/projects/" + boot.projectId + "/inbox-issues/");
  const labels = ["pending","declined","snoozed","accepted","duplicate"];
  const statusLabel = (value: number) => t("inbox_issue.status." + labels[value + 2] + ".title");
  const params = new URLSearchParams(location.search);
  let tab = $state<Tab>(params.get("currentTab") === "closed" ? "closed" : "open");
  let selected = $state(params.get("inboxIssueId") || params.get("issue") || "");
  let mobileDetail = $state(Boolean(params.get("inboxIssueId") || params.get("issue"))), filters = $state(false);
  let status = $state(""), priority = $state(""), order = $state("-issue__created_at"), cursor = $state(""), revision = $state(0);
  let modal = $state<Action | null>(null), editing = $state<Row | null>(null), busy = $state(false), failed = $state(false);
  let title = $state(""), description = $state(""), previous = $state(""), canDescribe = $state(false), rank = $state("none");
  let until = $state(""), term = $state(""), duplicate = $state("");
  const statuses = $derived(tab === "open" ? [-2,0] : [1,-1,2]);
  const data = $derived.by(():Promise<List> => {
    void revision;
    const p = new URLSearchParams({status:status || statuses.join(","), order_by:order, per_page:"40"});
    if (priority) p.set("priority", priority);
    if (cursor) p.set("cursor", cursor);
    return apiRequest("web", path+"?"+p);
  });
  const detail = $derived.by(():Promise<Row | null> => {
    void revision;
    return selected ? apiRequest("web",path + selected + "/") : Promise.resolve(null);
  });
  // The retained client selects the first request on desktop and keeps the list visible on phones.
  $effect(() => {
    const promise = data, id = selected;
    let current = true;
    if (!id) promise.then(list => {
      if (current && list.results[0]) navigate(list.results[0].issue.id, tab, false, true);
    }).catch(()=>{});
    return () => { current = false };
  });
  const matches = $derived.by(():Promise<{results:{issue:Array<{id:string;name:string;sequence_id:number}>}}> => {
    if (modal !== "duplicate") return Promise.resolve({results:{issue:[]}});
    return apiRequest("web",base+"/search/?"+new URLSearchParams({search:term,entities:"issue",project_id:boot.projectId!}));
  });
  function navigate(id:string, next:Tab, showMobile:boolean, replace=false) {
    if (next !== tab) { status=""; priority=""; cursor=""; }
    selected=id; tab=next; mobileDetail=showMobile; failed=false;
    const url=new URL(location.href);
    url.searchParams.delete("issue"); url.searchParams.set("currentTab",next);
    if(id) url.searchParams.set("inboxIssueId",id); else url.searchParams.delete("inboxIssueId");
    history[replace?"replaceState":"pushState"](history.state,"",url);
  }
  function open(action: Action, row: Row|null=null) {
    modal=action; editing=row; failed=false; title=row?.issue.name ?? ""; rank=row?.issue.priority ?? "none";
    previous=description=row?.issue.description_html ?? "";
    canDescribe=!row || (row.issue.can_edit_description && supportsHtml(previous));
    duplicate=""; term=""; until="";
  }
  function close() { modal=null; editing=null; failed=false; }
  function changeFilters() {cursor="";navigate("",tab,false,true);}
  async function save(event:SubmitEvent) {
    event.preventDefault();
    if (busy || !modal) return;
    busy=true;failed=false;
    try {
      if (modal==="create" || modal==="edit") {
        const issue:Record<string,string>={name:title.trim()};
        if (modal==="create" || rank!==editing?.issue.priority) issue.priority=rank;
        if(canDescribe && description!==previous) issue.description_html=description;
        const row:Row=await apiRequest("web",modal==="create"?path:path+editing!.issue.id+"/",modal==="create"?"POST":"PATCH",{issue});
        navigate(row.issue.id,[-2,0].includes(row.status)?"open":"closed",true);
      } else if (modal==="delete") {
        await apiRequest("web",path+editing!.issue.id+"/","DELETE");
        navigate("",tab,false,true);
      } else {
        const state=modal==="snooze"?0:modal==="decline"?-1:2;
        await setStatus(editing!,state);
      }
      close();revision++;
    } catch { failed=true } finally { busy=false }
  }
  async function setStatus(row:Row, state:number) {
    await apiRequest("web",path+row.issue.id+"/","PATCH",{status:state,...(state===0?{snoozed_till:new Date(until).toISOString()}:{}),...(state===2?{duplicate_to:duplicate}:{})});
    navigate(row.issue.id,[-2,0].includes(state)?"open":"closed",true);
  }
  async function moderate(row:Row,state:number) {
    if(busy)return; busy=true;failed=false;
    try {await setStatus(row,state);revision++} catch {failed=true} finally {busy=false}
  }
</script>
<svelte:head><title>{t("sidebar.intake")} · Backtask</title></svelte:head>
<header class="list-toolbar"><h1><Icon name="Intake"/>{t("sidebar.intake")}</h1><button onclick={()=>open("create")}>＋ {t("project_empty_state.intake_sidebar.cta_primary")}</button></header>
<div class="intake-layout" class:detail-open={mobileDetail}>
  <section class="requests" aria-label={t("sidebar.intake")}>
    <div class="tab-strip">
      {#each ["open","closed"] as value}<button aria-pressed={tab===value} onclick={()=>navigate("",value as Tab,false)}>{t("inbox_issue.tabs."+value)}</button>{/each}
      <button class="filters" aria-expanded={filters} aria-label={t("common.filters")} title={t("common.filters")} onclick={()=>filters=!filters}><Icon name="Filter"/></button>
    </div>
    {#if filters}<div class="request-filters">
      <label>{t("state")}<select bind:value={status} onchange={changeFilters}><option value="">{t("common.all")}</option>{#each statuses as value}<option value={String(value)}>{statusLabel(value)}</option>{/each}</select></label>
      <label>{t("priority")}<select bind:value={priority} onchange={changeFilters}><option value="">{t("common.all")}</option>{#each priorities as p}<option value={p}>{t(p)}</option>{/each}</select></label>
      <label>{t("common.order_by.label")}<select bind:value={order} onchange={changeFilters}>{#each [["-issue__created_at","created_at"],["-issue__updated_at","updated_at"],["issue__sequence_id","id"]] as [value,label]}<option value={value}>{t("inbox_issue.order_by."+label)}</option>{/each}</select></label>
    </div>{/if}
    {#await data}<p class="notice" role="status">{t("loading")}</p>{:then list}
      {#each list.results as row (row.issue.id)}
        <button class="entry" aria-pressed={row.issue.id===selected} onclick={()=>navigate(row.issue.id,tab,true)}>
          <span><small>{boot.projectIdentifier}-{row.issue.sequence_id}</small><small>{issueDate(row.created_at,boot.locale||"ja")}</small></span>
          <strong>{row.issue.name}</strong><span><small>{statusLabel(row.status)}</small><IssuePriority priority={row.issue.priority}/></span>
        </button>
      {:else}
        <div class="intake-empty"><img src={emptyIntake} alt=""/><h2>{t(priority||status?"common.search.no_results.title":tab==="open"?"project_empty_state.intake_sidebar.title":"inbox_issue.empty_state.sidebar_closed_tab.title")}</h2>
          {#if !priority && !status}<p>{t(tab==="open"?"project_empty_state.intake_sidebar.description":"inbox_issue.empty_state.sidebar_closed_tab.description")}</p>
          {#if tab==="open"}<button onclick={()=>open("create")}>{t("project_empty_state.intake_sidebar.cta_primary")}</button>{/if}{/if}
        </div>
      {/each}
      {#if list.prev_page_results}<button class="secondary" onclick={()=>{cursor=list.prev_cursor;selected=""}}>{t("common.back")}</button>{/if}
      {#if list.next_page_results}<button class="secondary" onclick={()=>{cursor=list.next_cursor;selected=""}}>{t("next")}</button>{/if}
    {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}
  </section>
  <article>
    <button class="mobile-back secondary" onclick={()=>{mobileDetail=false}}>{t("common.back")}</button>
    {#await detail}<p role="status">{t("loading")}</p>{:then row}{#if row}
      <div class="detail-head"><small>{boot.projectIdentifier}-{row.issue.sequence_id}</small><span>{statusLabel(row.status)}</span>
        {#if boot.mayWrite || boot.user?.id===row.created_by}<div><button class="secondary" onclick={()=>open("edit",row)}>{t("edit")}</button><button class="secondary" onclick={()=>open("delete",row)}>{t("delete")}</button></div>{/if}
      </div>
      {@const issuePath=base+"/projects/"+boot.projectId+"/issues/"+row.issue.id+"/"}
      <div class="request-body"><h2>{row.issue.name}</h2><IssuePriority priority={row.issue.priority}/>
        <div class="request-description issue-prose tiptap" use:highlightCode>{@html row.issue.description_display_html}</div>
        {#if row.status===1}<a data-plane-nav href={"/"+encodeURIComponent(boot.workspaceSlug!)+"/browse/"+encodeURIComponent(boot.projectIdentifier!)+"-"+row.issue.sequence_id+"/"}>{t("inbox_issue.actions.open")}</a>{/if}
        {#if row.status===0 && row.snoozed_till}<p>{t("inbox_issue.actions.snooze")} · {issueDate(row.snoozed_till,boot.locale||"ja")}</p>{/if}
        {#if boot.mayWrite && [-2,0].includes(row.status)}<div class="actions">
          <button disabled={busy} onclick={()=>moderate(row,1)}>{t("inbox_issue.actions.accept")}</button>
          <button class="secondary" disabled={busy} onclick={()=>open("decline",row)}>{t("inbox_issue.actions.decline")}</button>
          <button class="secondary" disabled={busy} onclick={()=>row.status===0?moderate(row,-2):open("snooze",row)}>{t("inbox_issue.actions."+(row.status===0?"unsnooze":"snooze"))}</button>
          <button class="secondary" disabled={busy} onclick={()=>open("duplicate",row)}>{t("inbox_issue.actions.mark_as_duplicate")}</button>
        </div>{/if}
        <Reactions path={issuePath+"reactions/"}/>
        {#if boot.mayWrite || row.created_by===boot.user?.id}<IssueVersionHistory versionPath={base+"/projects/"+boot.projectId+"/intake-work-items/"+row.issue.id+"/description-versions/"}/>{/if}
        <Attachments slug={boot.workspaceSlug!} project={boot.projectId!} issue={row.issue.id} mayWrite={!!boot.mayWrite || row.created_by===boot.user?.id}/>
        <Comments path={issuePath+"comments/"} history={issuePath+"history/"} reactionPath={id=>base+"/projects/"+boot.projectId+"/comments/"+id+"/reactions/"}/>
      </div>
    {:else}<div class="intake-empty"><img src={emptyIntake} alt=""/><h2>{t("project_empty_state.intake_main.title")}</h2></div>{/if}
    {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button onclick={()=>revision++}>{t("common.retry")}</button>{/await}
    {#if failed && !modal}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  </article>
</div>
{#if modal}
  <ProjectDialog title={t(modal==="create"?"inbox_issue.modal.title":modal==="edit"?"edit":modal==="delete"||modal==="decline"?"inbox_issue.modals."+modal+".title":"inbox_issue.actions."+(modal==="duplicate"?"mark_as_duplicate":"snooze"))} {close}>
    <form onsubmit={save}>
      {#if modal==="create" || modal==="edit"}
        <label>{t("title")}<input name="name" bind:value={title} required maxlength="255"/></label>
        {#if canDescribe}<div><span>{t("description")}</span><RichEditor initial={previous} name="description" label={t("description")} changed={html=>description=html}/></div>
        {:else if editing?.issue.description_display_html}<div class="issue-prose tiptap" use:highlightCode>{@html editing.issue.description_display_html}</div>{/if}
        {#if modal==="create" || boot.mayWrite || boot.workspaceRole!==5 && boot.projectRole!==5}<label>{t("priority")}<select name="priority" bind:value={rank}>{#each priorities as p}<option value={p}>{t(p)}</option>{/each}</select></label>{/if}
      {:else if modal==="duplicate"}
        <label>{t("search")}<input type="search" bind:value={term} oninput={()=>duplicate=""}/></label>
        {#await matches}<p role="status">{t("loading")}</p>{:then result}
          <label>{t("inbox_issue.actions.mark_as_duplicate")}<select required bind:value={duplicate}><option value="">{t("common.select")}</option>
            {#each result.results.issue.filter(item=>item.id!==editing?.issue.id) as item}<option value={item.id}>{boot.projectIdentifier}-{item.sequence_id} · {item.name}</option>{/each}</select></label>
        {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}
      {:else if modal==="snooze"}<label>{t("inbox_issue.actions.snooze")}<input type="datetime-local" required bind:value={until}/></label>
      {:else}<p>{t("inbox_issue.modals."+modal+".content",{value:boot.projectIdentifier+"-"+editing?.issue.sequence_id+" · "+editing?.issue.name})}</p>{/if}
      {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
      <footer><button type="button" class="secondary" onclick={close}>{t("cancel")}</button><button type="submit" disabled={busy || ((modal==="create" || modal==="edit") && !title.trim()) || (modal==="duplicate" && !duplicate)}>{t(modal==="create"?"common.create":modal==="delete"?"delete":modal==="decline"?"inbox_issue.actions.decline":"save_changes")}</button></footer>
    </form>
  </ProjectDialog>
{/if}
<style>
  .intake-layout{display:grid;grid-template-columns:minmax(245px,33.333%) minmax(0,1fr);min-height:calc(100dvh - 96px);color:var(--txt-primary)}
  .requests{border-right:1px solid var(--border-subtle);min-width:0}.tab-strip,.detail-head{display:flex;align-items:center;gap:14px;min-height:43px;padding:0 16px;border-bottom:1px solid var(--border-subtle)}
  .tab-strip button,.entry{background:transparent;color:inherit;border:0;border-radius:0;font-weight:500}.tab-strip button{height:43px;padding:0 3px;color:var(--txt-secondary);border-bottom:2px solid transparent}.tab-strip button[aria-pressed=true]{color:var(--txt-primary);border-color:var(--txt-primary)}.tab-strip .filters,.detail-head div{margin-left:auto}
  .entry{display:grid;gap:7px;text-align:start;width:100%;padding:13px 18px;border-bottom:1px solid var(--border-subtle)}.entry:hover,.entry[aria-pressed=true]{background:var(--bg-layer-1)}.entry>span,.detail-head div,.actions,footer{display:flex;align-items:center;gap:8px}.entry>span{justify-content:space-between}.entry strong,.request-body h2{overflow-wrap:anywhere}.entry strong{font-size:14px}.entry small,.detail-head small,.intake-empty p{color:var(--txt-secondary)}.detail-head>span{border:1px solid var(--border-subtle);border-radius:4px;padding:2px 6px;font-size:12px}
  .request-filters{padding:12px 14px;border-bottom:1px solid var(--border-subtle);display:grid;gap:8px}.request-filters label{display:grid;grid-template-columns:minmax(60px,1fr) minmax(0,2fr);align-items:center;font-size:12px}
  .intake-empty{display:flex;min-height:49vh;align-items:center;justify-content:center;flex-direction:column;text-align:center;padding:24px;gap:8px}.intake-empty img{width:78px;height:78px}.intake-empty h2{font-size:15px;margin:5px 0}.intake-empty p{font-size:13px;line-height:1.6;margin:0 0 8px}.request-body{padding:clamp(20px,4vw,52px);max-width:880px}.request-body h2{font-size:24px;line-height:1.4;margin:0 0 14px}.request-description{margin:24px 0;overflow-wrap:anywhere}.actions{flex-wrap:wrap;margin-top:30px;padding-top:16px;border-top:1px solid var(--border-subtle)}
  footer{justify-content:flex-end}.notice{padding:14px}.mobile-back{display:none}
  @media(max-width:760px){.intake-layout{display:block}.requests{border:0}.intake-layout:not(.detail-open) article,.detail-open .requests{display:none}.mobile-back{display:inline-flex;margin:8px 14px}.detail-head{flex-wrap:wrap}.request-body{padding:22px 16px}}
</style>
