<script lang="ts">
  import { highlightCode } from "../markdown/highlight";
  import { onMount, untrack } from "svelte";
  import { apiRequest, type Account } from "../auth/client";
  import { t } from "../surface";
  import Icon from "../navigation/Icon.svelte";
  import IssuePriority from "../issues/IssuePriority.svelte";
  import Feedback from "./Feedback.svelte";
  import BoardFilter from "./BoardFilter.svelte";
  import PublicIntake from "./PublicIntake.svelte";
  import SpaceUser from "./SpaceUser.svelte";
  import PoweredBy from "./PoweredBy.svelte";

  type Summary = {
    vote_items?: { actor: string; vote: number }[];
    reaction_items?: { actor: string; reaction: string }[];
    assignee_ids?: string[];
    id: string;
    name: string;
    sequence_id: number;
    state_id: string;
    priority: string;
    target_date?: string;
    label_ids?: string[];
    cycle_id?: string | null;
    module_ids?: string[];
    state__group?: string;
  };
  type Property = { id: string; name: string; color: string; group?: string };
  type Settings = {
    intake?:string|null;
    is_comments_enabled?: boolean;
    is_reactions_enabled?: boolean;
    is_votes_enabled?: boolean;
    view_props?: Record<string, boolean>;
    project_details?: { logo_props?: { in_use?: string; emoji?: { value: string } } };
  };
  let {
    anchor,
    project,
    items,
    settings,
    spacePath,
  }: {
    anchor: string;
    project: { identifier: string; name: string; description?: string };
    items: Summary[];
    settings: Settings;
    spacePath: string;
  } = $props();
  const embedded = window.self !== window.top;
  const root = $derived("/api/public/anchor/" + encodeURIComponent(anchor) + "/");
  const base = $derived(root + "issues/");
  const params = new URLSearchParams(location.search),
    peek = params.get("peekId");
  const layouts = $derived(
    ["list", "kanban"].filter((name) =>
      !Object.keys(settings.view_props ?? {}).length ? name === "list" : settings.view_props?.[name]
    )
  );
  const layout = $derived(layouts.includes(params.get("board") ?? "") ? params.get("board") : layouts[0]);
  const emoji = $derived.by(() => {
    const logo = settings.project_details?.logo_props,
      value = logo?.emoji?.value;
    if (logo?.in_use !== "emoji" || !value) return "";
    const codes = value.split("-").map(Number);
    return codes.every((n) => Number.isInteger(n) && n >= 0 && n <= 0x10ffff) ? String.fromCodePoint(...codes) : "";
  });
  let rows = $state(untrack(() => [...items]));
  let cursor = $state("100:1:0"),
    hasMore = $state(untrack(() => items.length === 100)),
    loading = $state(false),
    failed = $state(false);
  let states = $state<Property[]>([]),
    labels = $state<Property[]>([]),
    viewer = $state<Account | null>(null);
  let collapsed = $state<string[]>([]),
    mode = $state(localStorage.getItem("plane.space.peek") ?? "side"),
    copied = $state(false);
  let dark = $state(document.documentElement.dataset.theme === "dark");
  let dialog = $state<HTMLDialogElement>();
  const detail = $derived(peek ? apiRequest("space", base + encodeURIComponent(peek) + "/") : null);
  const groups = $derived.by(() => {
    const fallback = [...new Set(rows.map((row) => row.state_id))]
      .filter((id) => !states.some((s) => s.id === id))
      .map((id) => ({ id, name: "", color: "currentColor", group: rows.find(row=>row.state_id===id)?.state__group }));
    return [...states, ...fallback].map((state) => ({
      ...state,
      rows: rows.filter((row) => row.state_id === state.id),
    }));
  });
  onMount(() => {
    document.getElementById("plane-public-preview")?.remove();
    if (peek) dialog?.showModal();
    void Promise.all([
      apiRequest("space", root + "states/"),
      apiRequest("space", root + "labels/"),
      apiRequest("space", "/api/users/session/"),
    ])
      .then(([s, l, session]) => {
        states = s;
        labels = l;
        viewer = session.is_authenticated ? session.user : null;
      })
      .catch(() => (failed = true));
  });
  async function more() {
    if (loading) return;
    loading = true;
    failed = false;
    try {
      const query = new URLSearchParams(params);
      query.set("per_page", "100");
      query.set("cursor", cursor);
      const page = await apiRequest("space", base + "?" + query);
      const known = new Set(rows.map((row) => row.id));
      rows = [...rows, ...page.results.filter((row: Summary) => !known.has(row.id))];
      hasMore = page.next_page_results;
      cursor = page.next_cursor;
    } catch {
      failed = true;
    } finally {
      loading = false;
    }
  }
  function href(key: string, value: string | null) {
    const url = new URL(location.href);
    if (value) url.searchParams.set(key, value);
    else url.searchParams.delete(key);
    return url.pathname + url.search;
  }
  function description(html: string) {
    return new DOMParser().parseFromString(html, "text/html").body.textContent ?? "";
  }
  function toggleTheme() {
    dark = !dark;
    document.documentElement.dataset.theme = dark ? "dark" : "light";
    localStorage.setItem("theme", dark ? "dark" : "light");
  }
  function toggleGroup(id: string) {
    collapsed = collapsed.includes(id) ? collapsed.filter((value) => value !== id) : [...collapsed, id];
  }
  function closePeek() {
    location.assign(href("peekId", null));
  }
  async function copyLink() {
    try {
      await navigator.clipboard.writeText(location.href);
      copied = true;
    } catch {
      failed = true;
    }
  }
</script>
<svelte:head><title>{project.name} · Backtask Space</title></svelte:head>
<main class="plane-original space-surface">
<header class="space-board-header"><div class="space-project"><span class="space-project-logo">{#if emoji}{emoji}{:else if !settings.project_details}<Icon name="Projects"/>{/if}</span><h1>{project.name}</h1></div>
  <nav aria-label={t("common.layout")}><div class="space-layout">{#each layouts as key (key)}
    <a data-plane-nav href={href("board",key)} title={key === "kanban" ? "Kanban" : "List"} aria-label={key === "kanban" ? "Kanban" : "List"} aria-current={layout === key ? "page" : undefined}>
      {#if key === "list"}<Icon name="List"/>{:else}<svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" aria-hidden="true"><rect x="2" y="3" width="12" height="10" rx="1.5"/><path d="M6 3v10m4-10v10"/></svg>{/if}
    </a>
  {/each}</div>
  {#if !embedded && settings.intake}<a class="space-login" aria-current={params.has("intake") ? "page":undefined} href={href("intake",params.has("intake") ? null : "1")}>{t("inbox_issue.label")}</a>{/if}
  <BoardFilter {states} {labels}/><button class="space-theme" onclick={toggleTheme} aria-label={dark?"Switch to light theme":"Switch to dark theme"}>{dark?"☀":"☾"}</button>{#if !embedded}<SpaceUser user={viewer} {spacePath}/>{/if}</nav>
</header>
{#if !embedded && settings.intake && params.has("intake")}
  <PublicIntake {anchor} intake={settings.intake} {viewer} {spacePath}/>
{:else}
<BoardFilter {states} {labels} applied/>
<div class="space-groups" class:kanban={layout === "kanban"}>
{#each groups as group (group.id)}
  <section><button class="space-group-heading" aria-expanded={!collapsed.includes(group.id)} onclick={()=>toggleGroup(group.id)}><span class="group-state" style:color={group.color}><Icon name={"State-"+(group.group || "backlog")} size={14}/></span>{group.name || t("state")}<small>{group.rows.length}</small></button>
    {#if !collapsed.includes(group.id)}<ul>{#each group.rows as row (row.id)}
      <li><a data-plane-nav href={href("peekId",row.id)}><small>{project.identifier}-{row.sequence_id}</small><span>{row.name}</span>
        <span class="space-properties"><b><span class="group-state" style:color={group.color}><Icon name={"State-"+(group.group || "backlog")} size={13}/></span>{group.name}</b><b><IssuePriority priority={row.priority}/></b>
        <b title={t("labels")}><Icon name="Labels" size={12}/>{row.label_ids?.length || ""}</b><b title={t("assignees")}><Icon name="Members" size={12}/>{row.assignee_ids?.length || ""}</b>{#if row.target_date}<b>{row.target_date}</b>{/if}
        {#if row.module_ids?.length}<b><Icon name="Module" size={12}/>{t("common.modules")}</b>{/if}
        {#if row.cycle_id}<b><Icon name="Cycles" size={12}/>{t("common.cycle")}</b>{/if}</span></a>
        {#if layout === "kanban" && (settings.is_votes_enabled || settings.is_reactions_enabled)}
          <Feedback readOnly={embedded} compact path={base+encodeURIComponent(row.id)+"/"} {viewer} issue={row}
            {settings} {spacePath} {anchor} commentRoot={root+"comments/"}/>
        {/if}</li>
    {/each}</ul>{/if}
  </section>
{/each}
</div>
{#if hasMore}<button class="space-load" disabled={loading} onclick={more}>{t(loading?"loading":"load_more")}</button>{/if}
{#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
{#if peek}
  <dialog bind:this={dialog} class="space-peek" class:modal={mode==="modal"} class:full={mode==="full"} oncancel={(event)=>{event.preventDefault();closePeek()}} aria-label={t("work_items")}>
    <header><a data-plane-nav href={href("peekId",null)} aria-label={t("close")}><span aria-hidden="true">→</span></a>
      <label class="peek-mode"><span aria-hidden="true">◧</span><select aria-label={t("common.layout")} bind:value={mode} onchange={()=>localStorage.setItem("plane.space.peek",mode)}><option value="side">Side Peek</option><option value="modal">Modal</option><option value="full">Full Screen</option></select></label>
      <button aria-label={t("copy_link")} title={t("copy_link")} onclick={copyLink}>{copied?"✓":"↗"}</button></header>
    {#await detail}<p role="status">{t("loading")}</p>{:then issue}
      <div class="space-details"><small>{project.identifier}-{issue.sequence_id}</small><h2>{issue.name}</h2>
        {#if issue.description_rendered}<div class="space-description" use:highlightCode>{@html issue.description_rendered}</div>{:else if issue.description_rendered === undefined && issue.description_html}<p>{description(issue.description_html)}</p>{/if}
        <dl><dt>◉  {t("common.state")}</dt><dd>{states.find(s=>s.id===issue.state_id)?.name ?? "—"}</dd><dt>▥  {t("common.priority")}</dt><dd>{t(issue.priority)}</dd>
        {#if issue.start_date}<dt>{t("start_date")}</dt><dd>{issue.start_date}</dd>{/if}<dt>▦  {t("common.order_by.due_date")}</dt><dd>{issue.target_date || t("common.none")}</dd><dt>◇  {t("common.labels")}</dt><dd>{labels.filter(label=>issue.label_ids?.includes(label.id)).map(label=>label.name).join(", ") || t("common.none")}</dd></dl>
        {#if settings.is_comments_enabled || settings.is_votes_enabled || settings.is_reactions_enabled}<Feedback readOnly={embedded} path={base+encodeURIComponent(peek)+"/"} {issue} {settings} {spacePath} {viewer} {anchor} commentRoot={root+"comments/"}/>{/if}
      </div>
    {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}
  </dialog>
{/if}
{/if}
<PoweredBy/>
</main>
