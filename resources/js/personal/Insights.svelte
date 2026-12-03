<script lang="ts">
  import { getCsrfToken } from "../auth/client";
  import { downloadCsv } from "./chart-csv";
  import defaultCover from "./art/profile-cover.png?url";
  import priorityArt from "./art/priority.svg?url";
  import {bt} from "../backtask/text";
  import ProfileTasks from "./ProfileTasks.svelte";
  import Icon from "../navigation/Icon.svelte";
  import WorkspaceCharts from "./WorkspaceCharts.svelte";
  import { onMount } from "svelte";
  import { t, type Boot } from "../surface";
  import { get, workspaceApi, type Project, type Page } from "./client";
  let { boot }: { boot: Boot } = $props();
  interface Member {
    user_data: {
      display_name: string;
      first_name: string;
      last_name: string;
      avatar_url?: string | null;
      date_joined: string;
      user_timezone: string;
      cover_image_url?: string | null;
    };
    project_data: Project[];
  }
  interface Activity {
    id: string;
    comment: string;
    issue_detail?: { name: string; sequence_id: number };
    project_detail?: { identifier: string };
    verb: string;
    created_at: string;
  }
  interface Stats {
    created_issues: number;
    assigned_issues: number;
    subscribed_issues: number;
    completed_issues: number;
    state_distribution: { state_group: string; state_count: number }[];
    priority_distribution: { priority: string; priority_count: number }[];
  }
  interface ProjectStat {
    id: string;
    total_issues: number;
    completed_issues: number;
  }
  let showPerson = $state(false);
  let member = $state<Member | null>(null),
    stats = $state<Stats | null>(null),
    events = $state<Activity[]>([]),
    projects = $state<Project[]>([]),
    breakdown = $state<ProjectStat[]>([]);
  let metrics = $state<Record<string, { count: number }>>({}),
    selected = $state<string[]>([]),
    duration = $state(""),
    error = $state(""),
    loading = $state(true),
    next = $state("");
  const slug = $derived(boot.workspaceSlug || ""),
    base = $derived(workspaceApi(slug)),
    personal = $derived(boot.screen === "user-profile"),
    section = $derived(boot.section || (personal ? "summary" : "overview"));
  const profile = $derived("/" + slug + "/profile/" + boot.profileUserId + "/"),
    analytics = $derived("/" + slug + "/analytics/");
  const filters = $derived(
    new URLSearchParams({
      tab: section,
      ...(selected.length ? { project_ids: selected.join(",") } : {}),
      ...(duration ? { date_filter: duration } : {}),
    }).toString(),
  );
  const groups = ["backlog", "unstarted", "started", "completed", "cancelled"];
  const metricKeys: Record<string, string> = {
    total_users: "common.users",
    total_admins: "common.admins",
    total_members: "common.members",
    total_guests: "common.guests",
    total_projects: "common.projects",
    total_work_items: "common.work_items",
    total_cycles: "common.cycles",
    total_intake: "sidebar.intake",
  };
  const fail = (e: unknown) => {
    error = e instanceof Error ? e.message : t("error");
  };
  let downloading=$state(false);
  async function exportActivity(){
    if(!boot.profileUserId || downloading)return;
    downloading=true;
    try {
      const date=new Date();
      const day=[date.getFullYear(),date.getMonth()+1,date.getDate()].map(n=>String(n).padStart(2,"0")).join("-");
      const result=await fetch(base+"user-activity/"+boot.profileUserId+"/export/",{method:"POST",credentials:"same-origin",headers:{"X-CSRF-TOKEN":await getCsrfToken("web"),"Content-Type":"application/json",Accept:"text/csv"},body:JSON.stringify({date:day})});
      if(!result.ok)throw new Error(t("something_went_wrong_please_try_again"));
      downloadCsv("profile-activity-"+day+".csv",await result.blob());
    }catch(reason){fail(reason);}finally{downloading=false;}
  }
  async function loadAnalytics() {
    const query = "?" + filters;
    const result = await Promise.all([
      get<Record<string, { count: number }>>(
        base + "advance-analytics/" + query,
      ),
      get<ProjectStat[]>(base + "project-stats/" + query),
    ]);
    if (query === "?" + filters) [metrics,breakdown] = result;
  }
  async function loadActivity(cursor = "") {
    const page = await get<Page<Activity>>(
      base +
        "user-activity/" +
        boot.profileUserId +
        "/?per_page=40" +
        (cursor ? "&cursor=" + cursor : ""),
    );
    events = cursor ? [...events, ...page.results] : page.results;
    next = page.next_page_results ? page.next_cursor : "";
  }
  onMount(async () => {
    try {
      if (personal) {
        member = await get<Member>(
          base + "user-profile/" + boot.profileUserId + "/",
        );
        if (section === "summary") {
          stats = await get<Stats>(
            base + "user-stats/" + boot.profileUserId + "/",
          );
          await loadActivity();
        } else if (section === "activity") await loadActivity();
      } else {
        projects = await get<Project[]>(base + "projects/");
        await loadAnalytics();
      }
    } catch (e) {
      fail(e);
    } finally {
      loading = false;
    }
  });
</script>

<header class="personal-bar">
  <h1>
    <Icon name={personal ? "User" : "Analytics"} />{t(
      personal ? "sidebar.your_work" : "workspace_analytics.label",
    )}
  </h1>
  {#if personal && section==="activity" && (boot.workspaceRole??0)>=15}<button class="quiet" type="button" disabled={downloading} onclick={exportActivity}>{t("profile.stats.recent_activity."+(downloading?"button_loading":"button"))}</button>{/if}
  {#if personal}<button
      class="person-toggle quiet"
      aria-expanded={showPerson}
      aria-label={t("profile.label")}
      onclick={() => (showPerson = !showPerson)}><Icon name="User" /></button
    >{/if}
</header>
{#if error}<p role="alert">{error}</p>{/if}
<div class="personal-tabs">
  {#if personal}{#each ["summary", "assigned", "created", "subscribed", "activity"] as tab}<a
        data-plane-nav
        aria-current={section === tab ? "page" : undefined}
        href={profile + (tab === "summary" ? "" : tab + "/")}
        >{t("profile.tabs." + tab)}</a
      >{/each}
  {:else}<a
      data-plane-nav
      href={analytics + "overview/"}
      aria-current={section === "overview" ? "page" : undefined}
      >{t("common.overview")}</a
    ><a
      data-plane-nav
      href={analytics + "work-items/"}
      aria-current={section === "work-items" ? "page" : undefined}
      >{t("sidebar.work_items")}</a
    ><details class="analysis-projects">
       <summary>{selected.length ? t("common.projects")+" ("+selected.length+")" : t("workspace_analytics.all_projects")}</summary>
       <fieldset><legend>{t("common.projects")}</legend>
         {#each projects.filter(p=>p.member_role && !p.archived_at) as p}<label><input type="checkbox" value={p.id} bind:group={selected} onchange={()=>queueMicrotask(()=>loadAnalytics().catch(fail))}/>{p.name}</label>{/each}
       </fieldset>
     </details><select aria-label={t("common.duration")} bind:value={duration} onchange={()=>loadAnalytics().catch(fail)}>
       <option value="">{t("common.duration")}</option><option value="yesterday">{bt("yesterday")}</option>
       <option value="last_7_days">{bt("last7")}</option><option value="last_30_days">{bt("last30")}</option>
       <option value="last_3_months">{bt("last90")}</option></select
    >{/if}
</div>
{#if loading}<p aria-busy="true">{t("loading")}</p>{:else if personal && member}
  <div class="profile-layout">
    <aside class="profile-side" class:open={showPerson}>
      <div class="profile-cover">
        <img
          src={member.user_data.cover_image_url || defaultCover}
          alt=""
        />{#if boot.profileUserId === boot.user?.id}<a
            data-plane-nav
            aria-label={t("common.edit")}
            href="/settings/profile/general/"><Icon name="Drafts" /></a
          >{/if}
      </div>
      <header class="profile-heading">
        {#if member.user_data.avatar_url}<img
            src={member.user_data.avatar_url}
            alt=""
          />{:else}<span>{member.user_data.display_name.slice(0, 1)}</span>{/if}
        <div>
          <h2>
            {[member.user_data.first_name, member.user_data.last_name]
              .filter(Boolean)
              .join(" ") || member.user_data.display_name}
          </h2>
          <small>({member.user_data.display_name})</small>
        </div>
      </header>
      <dl>
        <dt>{t("profile.details.joined_on")}</dt>
        <dd>
          {new Date(member.user_data.date_joined).toLocaleDateString(
            boot.locale,
          )}
        </dd>
        <dt>{t("timezone")}</dt>
        <dd>{member.user_data.user_timezone}</dd>
      </dl>
      <h3>{t("common.projects")}</h3>
      {#each member.project_data as p}<a
          data-plane-nav
          href={"/" + slug + "/projects/" + p.id + "/issues/"}>{p.name}</a
        >{/each}
    </aside>
    <section class="insights-body">
      {#if section === "summary" && stats}
        <h3>{t("profile.stats.overview")}</h3>
        <div class="profile-counts">
          {#each [["created", stats.created_issues], ["assigned", stats.assigned_issues], ["subscribed", stats.subscribed_issues]] as card}
            <a data-plane-nav href={profile + card[0] + "/"}
              ><span>{t("profile.stats." + card[0])}</span><strong
                >{card[1]}</strong
              ></a
            >{/each}
        </div>
        <h3>{t("profile.stats.workload")}</h3>
        <div class="profile-counts workload">
          {#each groups as group}<div>
              <span
                ><i data-state={group}></i>{t(
                  "workspace_projects.state." + group,
                )}</span
              ><strong
                >{stats.state_distribution.find(
                  (row) => row.state_group === group,
                )?.state_count || 0}</strong
              >
            </div>{/each}
        </div>
        <div class="profile-charts">
          {#each ["priority", "state"] as distribution}<section>
              <h3>
                {t("profile.stats." + distribution + "_distribution.title")}
              </h3>
              <div class="profile-dist">
                {#if !stats.assigned_issues}<img src={priorityArt} alt="" />
                  <p>
                    {t(
                      "workspace_empty_state.your_work_by_" +
                        distribution +
                        ".title",
                    )}
                  </p>
                {:else if distribution === "priority"}{#each stats.priority_distribution as row}<div
                      class="metric-line"
                    >
                      <span>{t(row.priority)}</span><meter
                        min="0"
                        max={stats.assigned_issues}
                        value={row.priority_count}
                      ></meter><strong>{row.priority_count}</strong>
                    </div>{/each}
                {:else}{#each stats.state_distribution as row}<div
                      class="metric-line"
                    >
                      <span
                        >{t(
                          "workspace_projects.state." + row.state_group,
                        )}</span
                      ><meter
                        min="0"
                        max={stats.assigned_issues}
                        value={row.state_count}
                      ></meter><strong>{row.state_count}</strong>
                    </div>{/each}{/if}
              </div>
            </section>{/each}
        </div>
      {/if}
      {#if section === "activity" || section === "summary"}<h3>
          {t("profile.stats.recent_activity.title")}
        </h3>
        {#each events as e}<div class="metric-line">
            <span
              >{e.comment || e.verb}
              {#if e.issue_detail && e.project_detail}<a
                  data-plane-nav
                  href={"/" +
                    slug +
                    "/browse/" +
                    e.project_detail.identifier +
                    "-" +
                    e.issue_detail.sequence_id +
                    "/"}
                  >{e.project_detail.identifier}-{e.issue_detail.sequence_id}
                  {e.issue_detail.name}</a
                >{/if}</span
            ><small>{new Date(e.created_at).toLocaleDateString()}</small>
          </div>{:else}<p class="muted">
            {t("activity_empty_state.no_activity")}
          </p>{/each}{#if section === "activity" && next}<button
            onclick={() => loadActivity(next).catch(fail)}
            >{t("common.load_more")}</button
          >{/if}
      {:else}<ProfileTasks
          {slug}
          person={boot.profileUserId!}
          {section}
          projects={member.project_data}
        />{/if}
    </section>
  </div>
{:else if !personal}<div class="insights-body">
    <h2>
      {t(section === "overview" ? "common.overview" : "sidebar.work_items")}
    </h2>
    <div class="metric-grid">
      {#each Object.entries(metrics) as [key, value]}<div>
          <span
            >{metricKeys[key]
              ? t("workspace_analytics.total", { entity: t(metricKeys[key]) })
              : t("workspace_analytics." + key, {
                  entity: t("sidebar.work_items"),
                })}</span
          ><strong>{value.count}</strong>
        </div>{/each}
    </div>
    {#key filters}<WorkspaceCharts {base} {section} {filters} />{/key}
    {#if section === "overview"}<section class="widget project-insights">
        <h2>{t("workspace_analytics.active_projects")}</h2>
        <p>{t("workspace_analytics.summary_of_projects")}</p>
        {#each breakdown as entry}<div class="metric-line">
            <a
              data-plane-nav
              href={"/" + slug + "/projects/" + entry.id + "/issues/"}
              >{projects.find((p) => p.id === entry.id)?.name}</a
            ><meter
              min="0"
              max={Math.max(1, ...breakdown.map((p) => p.total_issues))}
              value={entry.total_issues}
            ></meter><strong>{entry.total_issues}</strong>
          </div>{/each}
      </section>{/if}
  </div>{/if}

<style>.analysis-projects{position:relative}.analysis-projects summary{cursor:pointer;white-space:nowrap}.analysis-projects fieldset{position:absolute;z-index:4;min-width:12rem;right:0;top:100%;background:var(--bg-canvas);border:1px solid var(--border-subtle);border-radius:6px;padding:.55rem}.analysis-projects label{display:flex;gap:.5rem;align-items:center;padding:.25rem}</style>
