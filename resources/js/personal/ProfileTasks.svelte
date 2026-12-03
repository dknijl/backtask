<script lang="ts">
  import { onMount } from "svelte";
  import { t } from "../surface";
  import IssuePriority from "../issues/IssuePriority.svelte";
  import IssueStateBadge from "../issues/IssueStateBadge.svelte";
  import { priorities, type WorkItem } from "../issues/presentation";
  import { get, workspaceApi, type Page, type Project } from "./client";
  import taskArt from "./art/work-item.svg?url";
  let {
    slug,
    person,
    section,
    projects,
  }: { slug: string; person: string; section: string; projects: Project[] } =
    $props();
  type Task = WorkItem & {
    identifier: string;
    project_id: string;
    project_name: string;
    state_group: string;
    state_name: string;
    state_color: string;
    attachment_count: number;
    sub_issues_count: number;
  };
  type Group = "" | "priority" | "state_detail.group" | "project" | "labels";
  type Layout = "list" | "kanban";
  interface Preferences {
    display_filters?: {
      layout?: Layout;
      group_by?: Group | null;
      order_by?: string;
      show_empty_groups?: boolean;
      sub_issue?: boolean;
    };
    display_properties?: Record<string, boolean>;
  }
  interface Entry {
    key: string;
    workspaceSlug: string;
    viewId: string;
    userId?: string;
    filters: Preferences;
  }
  const stateGroups = [
    "backlog",
    "unstarted",
    "started",
    "completed",
    "cancelled",
  ];
  const ordering: Record<string, string> = {
    "-created_at": "common.created_on",
    "-updated_at": "common.updated_on",
    start_date: "start_date",
    "-priority": "priority",
    sort_order: "common.order_by.manual",
  };
  const groupNames: Record<Group, string> = {
    "": "common.none",
    priority: "priority",
    "state_detail.group": "common.state_group",
    project: "common.project",
    labels: "labels",
  };
  const displayNames: Record<string, string> = {
    key: "issue.display.properties.id",
    state: "state",
    priority: "priority",
    labels: "labels",
    start_date: "start_date",
    due_date: "due_date",
    created_on: "common.created_on",
    updated_on: "common.updated_on",
    attachment_count: "issue.display.properties.attachment_count",
    sub_issue_count: "issue.display.properties.sub_issue_count",
  };
  let layout = $state<Layout>("list"),
    group = $state<Group>(""),
    order = $state("-created_at"),
    showEmpty = $state(true),
    subIssue = $state(false);
  let properties = $state<Record<string, boolean>>({
    key: true,
    state: true,
    priority: true,
    labels: true,
  });
  let filter = $state({
    priority: "",
    state_group: "",
    labels: "",
    start_date: "",
    target_date: "",
  });
  let counts = $state<Record<string, number>>({});
  const apiGroups: Record<Group, string> = {
    "": "",
    priority: "priority",
    "state_detail.group": "state__group",
    project: "project_id",
    labels: "labels__id",
  };
  let rows = $state<Task[]>([]),
    labels = $state<{ id: string; name: string }[]>([]),
    total = $state(0),
    next = $state(""),
    busy = $state(true),
    error = $state("");
  let generation = 0;
  const base = $derived(workspaceApi(slug));
  const matches = (entry: Entry) =>
    entry.key === "PROFILE" &&
    entry.workspaceSlug === slug &&
    entry.viewId === person &&
    !entry.userId;
  const readEntries = (): Entry[] => {
    const data = JSON.parse(
      localStorage.getItem("issue_local_filters") ?? "[]",
    );
    return Array.isArray(data) ? data : [];
  };
  function restore() {
    try {
      const prefs = readEntries().find(matches)?.filters;
      const data = prefs?.display_filters;
      layout = data?.layout === "kanban" ? "kanban" : "list";
      group =
        data?.group_by && Object.hasOwn(groupNames, data.group_by)
          ? data.group_by
          : layout === "kanban"
            ? "priority"
            : "";
      order =
        data?.order_by && Object.hasOwn(ordering, data.order_by)
          ? data.order_by
          : "-created_at";
      showEmpty = data?.show_empty_groups ?? true;
      subIssue = data?.sub_issue ?? false;
      properties = { ...properties, ...prefs?.display_properties };
    } catch {}
  }
  function persist() {
    try {
      const entries = readEntries();
      let entry = entries.find(matches);
      if (!entry) {
        entry = {
          key: "PROFILE",
          workspaceSlug: slug,
          viewId: person,
          filters: {},
        };
        entries.push(entry);
      }
      entry.filters = {
        ...entry.filters,
        display_filters: {
          ...entry.filters?.display_filters,
          layout,
          group_by: group || null,
          order_by: order,
          show_empty_groups: showEmpty,
          sub_issue: subIssue,
        },
        display_properties: {
          ...entry.filters?.display_properties,
          ...properties,
        },
      };
      localStorage.setItem("issue_local_filters", JSON.stringify(entries));
    } catch {}
  }
  async function load(cursor = "") {
    const task = ++generation;
    busy = true;
    error = "";
    try {
      const params = new URLSearchParams({
        type: section,
        per_page: "100",
        order_by: order,
        sub_issue: String(subIssue),
      });
      for (const [field, value] of Object.entries(filter))
        if (value) params.set(field, value);
      if (cursor) params.set("cursor", cursor);
      if (group) params.set("group_by", apiGroups[group]);
      const page = await get<
        Omit<Page<Task>, "results"> & {
          results:
            Task[] | Record<string, { results: Task[]; total_results: number }>;
        }
      >(base + "user-issues/" + person + "/?" + params);
      if (task !== generation) return;
      let additions: Task[];
      if (Array.isArray(page.results)) {
        counts = {};
        additions = page.results;
      } else {
        counts = Object.fromEntries(
          Object.entries(page.results).map(([key, lane]) => [
            key === "None" ? "none" : key,
            lane.total_results,
          ]),
        );
        additions = Object.values(page.results).flatMap((lane) => lane.results);
      }
      // A work item with several labels can occur in multiple lanes, or on different lane pages.
      rows = Array.from(
        new Map(
          [...(cursor ? rows : []), ...additions].map((issue) => [
            issue.id,
            issue,
          ]),
        ).values(),
      );
      total = page.total_count;
      next = page.next_page_results ? page.next_cursor : "";
    } catch (e) {
      if (task === generation)
        error = e instanceof Error ? e.message : t("error");
    } finally {
      if (task === generation) busy = false;
    }
  }
  function changeLayout(value: Layout) {
    layout = value;
    if (layout === "kanban" && !group) group = "priority";
    persist();
    void load();
  }
  function groupKeys(item: Task): string[] {
    if (group === "labels")
      return item.label_ids?.length ? item.label_ids : ["none"];
    if (group === "priority") return [item.priority];
    if (group === "state_detail.group") return [item.state_group];
    if (group === "project") return [item.project_id];
    return ["all"];
  }
  const sections = $derived.by(() => {
    const map = new Map<string, Task[]>();
    if (showEmpty && group) {
      const keys =
        group === "priority"
          ? priorities
          : group === "state_detail.group"
            ? stateGroups
            : group === "project"
              ? projects.map((p) => p.id)
              : ["none", ...labels.map((l) => l.id)];
      for (const k of keys) map.set(k, []);
    }
    for (const row of rows)
      for (const key of groupKeys(row)) {
        if (!map.has(key)) map.set(key, []);
        map.get(key)!.push(row);
      }
    return map;
  });
  function heading(key: string) {
    if (group === "project")
      return (
        projects.find((p) => p.id === key)?.name ||
        rows.find((r) => r.project_id === key)?.project_name
      );
    if (group === "labels")
      return labels.find((l) => l.id === key)?.name || t("none");
    if (group === "state_detail.group")
      return t("workspace_projects.state." + key);
    return group === "priority" ? t(key) : t("issue.all");
  }
  onMount(() => {
    restore();
    void get<{ id: string; name: string }[]>(base + "labels/")
      .then((items) => {
        labels = items;
      })
      .catch((e) => {
        error = e.message;
      });
    void load();
    return () => {
      generation++;
    };
  });
</script>

<div class="profile-task-tools">
  {#each ["list", "kanban"] as mode}<button
      aria-pressed={layout === mode}
      aria-label={t("issue.layouts.title." + mode)}
      title={t("issue.layouts.title." + mode)}
      onclick={() => changeLayout(mode as Layout)}
      >{mode === "list" ? "☰" : "▥"}</button
    >{/each}
  <details>
    <summary>{t("common.filters")}</summary>
    <div class="profile-options">
      <label
        >{t("priority")}<select
          aria-label={t("priority")}
          bind:value={filter.priority}
          onchange={() => load()}
          ><option value="">{t("common.none")}</option
          >{#each priorities as value}<option {value}>{t(value)}</option
            >{/each}</select
        ></label
      >
      <label
        >{t("common.state_group")}<select
          bind:value={filter.state_group}
          onchange={() => load()}
          ><option value="">{t("common.none")}</option
          >{#each stateGroups as value}<option {value}
              >{t("workspace_projects.state." + value)}</option
            >{/each}</select
        ></label
      >
      <label
        >{t("labels")}<select bind:value={filter.labels} onchange={() => load()}
          ><option value="">{t("common.none")}</option
          >{#each labels as label}<option value={label.id}>{label.name}</option
            >{/each}</select
        ></label
      >
      {#each ["start_date", "target_date"] as field}<label
          >{t(field)}<input
            type="date"
            bind:value={filter[field as "start_date" | "target_date"]}
            onchange={() => load()}
          /></label
        >{/each}
    </div>
  </details>
  <details>
    <summary>{t("common.display")}</summary>
    <div class="profile-options">
      <label
        >{t("common.group_by")}<select
          bind:value={group}
          onchange={() => {
            persist();
            void load();
          }}
          >{#each Object.entries(groupNames) as [key, title]}{#if key || layout !== "kanban"}<option
                value={key}>{t(title)}</option
              >{/if}{/each}</select
        ></label
      >
      <label
        >{t("common.sort.label")}<select
          bind:value={order}
          onchange={() => {
            persist();
            void load();
          }}
          >{#each Object.entries(ordering) as [key, title]}<option value={key}
              >{t(title)}</option
            >{/each}</select
        ></label
      >
      <label
        ><input
          type="checkbox"
          bind:checked={showEmpty}
          onchange={persist}
        />{t("issue.display.extra.show_empty_groups")}</label
      >
      <label
        ><input
          type="checkbox"
          bind:checked={subIssue}
          onchange={() => {
            persist();
            void load();
          }}
        />{t("issue.display.extra.show_sub_issues")}</label
      >
      <fieldset>
        <legend>{t("issue.display.properties.label")}</legend
        >{#each Object.entries(displayNames) as [key, title]}<label
            ><input
              type="checkbox"
              bind:checked={properties[key]}
              onchange={persist}
            />{t(title)}</label
          >{/each}
      </fieldset>
    </div>
  </details>
</div>
{#if error}<p role="alert">{error}</p>{/if}
{#if busy && !rows.length}<p aria-busy="true">{t("loading")}</p>
{:else if rows.length}
  <div class="profile-task-collection" class:board={layout === "kanban"}>
    {#each sections as [key, items]}<section>
        <h3>
          {heading(key)}
          <small>{group ? (counts[key] ?? items.length) : total}</small>
        </h3>
        {#each items as item (item.id)}
          <a
            class="profile-task"
            data-plane-nav
            href={"/" +
              slug +
              "/browse/" +
              item.identifier +
              "-" +
              item.sequence_id +
              "/"}
          >
            {#if properties.key}<small
                >{item.identifier}-{item.sequence_id}</small
              >{/if}<strong>{item.name}</strong>
            {#if properties.state}<IssueStateBadge
                state={{
                  id: item.state_id,
                  name: item.state_name,
                  group: item.state_group,
                  color: item.state_color,
                }}
              />{/if}
            {#if properties.priority}<IssuePriority
                priority={item.priority}
              />{/if}
            {#if properties.labels}{#each item.label_ids ?? [] as id}{@const label =
                  labels.find((l) => l.id === id)}{#if label}<small
                    >{label.name}</small
                  >{/if}{/each}{/if}
            {#each [["start_date", item.start_date], ["due_date", item.target_date], ["created_on", item.created_at], ["updated_on", item.updated_at]] as [field, date]}{#if properties[String(field)] && date}<time
                  datetime={date}>{date.slice(0, 10)}</time
                >{/if}{/each}
            {#if properties.attachment_count}<small
                >{t(displayNames.attachment_count)}
                {item.attachment_count}</small
              >{/if}{#if properties.sub_issue_count}<small
                >{t(displayNames.sub_issue_count)}
                {item.sub_issues_count}</small
              >{/if}
          </a>
        {:else}<p class="muted">{t("common.no_items_in_this_group")}</p>{/each}
      </section>{/each}
  </div>
  {#if next}<button disabled={busy} onclick={() => load(next)}
      >{t("common.load_more")}</button
    >{/if}
{:else}<div class="personal-empty profile-task-empty">
    <div>
      <img src={taskArt} alt="" />
      <h2>{t("profile.empty_state." + section + ".title")}</h2>
      <p>{t("profile.empty_state." + section + ".description")}</p>
    </div>
  </div>{/if}
