<script lang="ts">
  import { onMount } from "svelte";
  import { t } from "../surface";
  import {saveChartCsv} from "./chart-csv";
  import TrendChart from "./TrendChart.svelte";
  import { get } from "./client";
  let {
    base,
    section,
    filters, projectMode = false, mayReadStats = true,
  }: { base: string; section: string; filters: string; projectMode?:boolean;mayReadStats?:boolean } = $props();
  interface Count {
    key: string;
    created_issues: number;
    completed_issues: number;
    name: string;
    count: number;
    [key: string]: string | number;
  }
  interface Data {
    data: Count[];
    schema: Record<string, string>;
  }
  interface TableRow {
    project_id: string;
    project__name: string;
    [key: string]: string | number;
  }
  let totals = $state<Count[]>([]),
    trend = $state<Count[]>([]),
    grouped = $state<Data>({ data: [], schema: {} }),
    table = $state<TableRow[]>([]),
    error = $state(""),
    loading = $state(true);
  let axis = $state("PRIORITY"),
    group = $state(""),
    generation = 0;
  const types: Record<string, string> = {
    STATES: "state", STATE_GROUPS: "common.state_group", PRIORITY: "priority", LABELS: "labels", ASSIGNEES: "assignee",
    ESTIMATE_POINTS: "estimate", CYCLES: "cycles", MODULES: "modules", COMPLETED_AT: "common.completed_on",
    TARGET_DATE: "due_date", START_DATE: "start_date", CREATED_AT: "common.created_on", CREATED_BY: "common.created_by",
  };
  const stateKeys: Record<string, string> = {
    backlog_work_items: "backlog",
    un_started_work_items: "unstarted",
    started_work_items: "started",
    completed_work_items: "completed",
    cancelled_work_items: "cancelled",
  };
  async function load() {
    const guard = ++generation;
    const charts = base + "advance-analytics-charts/?" + filters + "&type=";
    loading = true;
    error = "";
    try {
      if (section === "overview") {
        const data = await get<Count[]>(charts + "projects");
        if (guard === generation) totals = data;
      } else {
        const [periods, category, rows] = await Promise.all([
          get<Data>(charts + "work-items"),
          get<Data>(
            charts +
              "custom-work-items&x_axis=" +
              axis +
              (group ? "&group_by=" + group : ""),
          ),
          mayReadStats ? get<TableRow[]>(
            base + "advance-analytics-stats/?" + filters + "&type=work-items",
          ) : [],
        ]);
        if (guard === generation) {
          trend = periods.data;
          grouped = category;
          table = rows;
        }
      }
    } catch (e) {
      if (guard === generation)
        error = e instanceof Error ? e.message : t("error");
    } finally {
      if (guard === generation) loading = false;
    }
  }
  onMount(() => {
    load();
    return () => {
      generation++;
    };
  });
  // The SVG shares its data with the accessible legend.
  function point(index: number, length: number, value = 1): string {
    const angle = (index * Math.PI * 2) / length - Math.PI / 2;
    return [
      125 + Math.cos(angle) * 80 * value,
      112 + Math.sin(angle) * 80 * value,
    ].join(",");
  }
  const overviewKeys:Record<string,string>={work_items:"sidebar.work_items",cycles:"cycles",modules:"modules",intake:"sidebar.intake",pages:"pages",members:"members",views:"views"};
  const colors=["#7554cb","#1897d3","#dc6a28","#439b73","#be547d","#6f9b38"];
  const category=(name:string,property:string)=>name.toLowerCase()==="none"?t("none"):property==="STATE_GROUPS"?t("workspace_projects.state."+name):property==="PRIORITY"?t(name):name;
  let categorySearch=$state("");
  const visibleCategories=$derived(grouped.data.filter(row=>category(String(row.name),axis).toLowerCase().includes(categorySearch.toLowerCase())));
  function exportCategories(){
    const entries=group?Object.entries(grouped.schema):[];
    saveChartCsv("work-item-breakdown.csv",[[t(types[axis]),t("sidebar.work_items"),...entries.map(([,label])=>category(label,group))],
      ...visibleCategories.map(row=>[category(String(row.name),axis),row.count,...entries.map(([k])=>row[k]??0)])]);
  }
  function download() {
    const columns = [projectMode ? "display_name" : "project__name", ...Object.keys(stateKeys)];
    const data = [[t(projectMode ? "assignee" : "common.project"), ...Object.values(stateKeys).map(s=>t("workspace_projects.state."+s))], ...table.map((r) => columns.map((k) => r[k] ?? t("unassigned")))];
    saveChartCsv("work-item-insights.csv",data);
  }
</script>

{#if error}<p role="alert">{error}</p>{/if}
{#if section === "overview"}
  <section class="chart-section">
    <h2>{t("workspace_analytics.project_insights")}</h2>
    <p>{t("workspace_analytics.summary_of_projects")}</p>
    {#if totals.length}<div class="radar-wrap">
        <svg viewBox="0 0 250 225" aria-hidden="true"
          >{#each [0.25, 0.5, 0.75, 1] as radius}<polygon
              points={totals
                .map((row, index) => point(index, totals.length, radius))
                .join(" ")}
              class="radar-grid"
            />{/each}
          <polygon
            class="radar-value"
            points={totals
              .map((row, index) =>
                point(
                  index,
                  totals.length,
                  row.count / Math.max(1, ...totals.map((r) => r.count)),
                ),
              )
              .join(" ")}
          /></svg
        >
        <dl>
          {#each totals as row}<div>
              <dt>{overviewKeys[row.key]?t(overviewKeys[row.key]):row.name}</dt>
              <dd>{row.count}</dd>
            </div>{/each}
        </dl>
      </div>{/if}
  </section>
{:else}
  <section class="chart-section">
    <h2>{t("workspace_analytics.created_vs_resolved")}</h2>
    <TrendChart periods={trend}/>
  </section>
  <section class="chart-section">
    <header>
      <h2>{t("workspace_analytics.customized_insights")}</h2>
      <label
        >X <select bind:value={axis} onchange={load}
          >{#each Object.entries(types) as [key, label]}<option value={key} disabled={key===group}
              >{t(label)}</option
            >{/each}</select
        ></label
      >
      <label
        >{t("common.group_by")} <select bind:value={group} onchange={load}
          ><option value="">{t("none")}</option
          >{#each Object.entries(types) as [key, label]}<option value={key} disabled={key===axis}
              >{t(label)}</option
            >{/each}</select
        ></label
      >
    </header>
    {#if grouped.data.length}
      {@const maximum=Math.max(1,...grouped.data.map(row=>row.count))}
      <div class="category-chart" aria-label={t("workspace_analytics.customized_insights")}>{#each grouped.data as row}<div class="category-column"><div class="category-track"><div class="category-stack" style:height={(row.count/maximum*100)+"%"}>
        {#if group}{#each Object.entries(grouped.schema) as [key,label],i}{#if row[key]}<i title={category(label,group)+" · "+row[key]} style:height={(Number(row[key])/row.count*100)+"%"} style:background={colors[i%colors.length]}></i>{/if}{/each}{:else}<i style="height:100%" title={String(row.count)}></i>{/if}
      </div></div><small>{category(String(row.name),axis)}</small></div>{/each}</div>
      {#if group}<div class="chart-legend">{#each Object.entries(grouped.schema) as [,label],i}<span><i style:background={colors[i%colors.length]}></i>{category(label,group)}</span>{/each}</div>{/if}
      <div class="chart-data-tools"><input type="search" aria-label={t("search")} bind:value={categorySearch}/><button onclick={exportCategories} disabled={!visibleCategories.length}>CSV</button></div>
      <div class="stats-table category-table"><table><thead><tr><th>{t(types[axis])}</th><th>{t("sidebar.work_items")}</th>{#if group}{#each Object.values(grouped.schema) as label}<th>{category(label,group)}</th>{/each}{/if}</tr></thead><tbody>{#each visibleCategories as row}<tr><th>{category(String(row.name),axis)}</th><td>{row.count}</td>{#if group}{#each Object.keys(grouped.schema) as k}<td>{row[k]??0}</td>{/each}{/if}</tr>{/each}</tbody></table></div>
    {:else if !loading}<p>{t("workspace_analytics.empty_state.customized_insights.title")}</p>{/if}
  </section>
  {#if mayReadStats}<section class="chart-section">
    <header>
      <h2>{t(projectMode ? "assignees" : "workspace_analytics.summary_of_projects")}</h2>
      <button onclick={download} disabled={!table.length}>{t("export")}</button>
    </header>
    <div class="stats-table">
      <table>
        <thead
          ><tr
            ><th>{t(projectMode ? "assignee" : "common.project")}</th
            >{#each Object.values(stateKeys) as state}<th
                >{t("workspace_projects.state." + state)}</th
              >{/each}</tr
          ></thead
        ><tbody
          >{#each table as row}<tr
              ><th>{projectMode ? row.display_name || t("unassigned") : row.project__name}</th
              >{#each Object.keys(stateKeys) as key}<td>{row[key]}</td
                >{/each}</tr
            >{/each}</tbody
        >
      </table>
    </div>
  </section>{/if}
{/if}

<style>.category-chart{display:flex;align-items:stretch;overflow:auto;min-height:150px;gap:clamp(6px,2vw,22px);border-bottom:1px solid var(--border-subtle);margin:1rem 0}.category-column{min-width:52px;flex:1;text-align:center;max-width:250px}.category-track{height:150px;display:flex;align-items:end;justify-content:center}.category-stack{display:flex;flex-direction:column-reverse;min-width:20px;width:58%;max-width:90px}.category-stack i,.chart-legend i{display:block;background:#7554cb}.category-column small{display:block;overflow-wrap:anywhere;padding:.4rem}.chart-legend,.chart-data-tools{display:flex;flex-wrap:wrap;align-items:center;gap:.7rem;margin:.5rem 0}.chart-legend span{display:inline-flex;align-items:center;gap:5px}.chart-legend i{width:9px;height:9px;border-radius:50%}.chart-data-tools{justify-content:space-between}.chart-data-tools input{max-width:62%}.category-table{overflow:auto}</style>
