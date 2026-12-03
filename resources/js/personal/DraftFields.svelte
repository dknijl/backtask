<script lang="ts" module>
  export interface DraftProperties {
    state_id?: string | null;
    assignee_ids?: string[];
    notify_ids?: string[];
    label_ids?: string[];
    cycle_id?: string | null;
    module_ids?: string[];
    start_date?: string | null;
    target_date?: string | null;
    parent_id?: string | null;
  }
</script>

<script lang="ts">
  import { bt } from "../backtask/text";
  import { onMount } from "svelte";
  import { t } from "../surface";
  import { get, type Project } from "./client";
  interface Choice {
    id: string;
    name: string;
  }
  interface Member {
    member: { id: string; display_name: string };
    role: number;
  }
  let {
    base,
    project,
    initial,
    changed,
  }: {
    base: string;
    project: Project;
    initial: DraftProperties;
    changed: (fields: Partial<DraftProperties>) => void;
  } = $props();
  let states = $state<Choice[]>([]),
    labels = $state<Choice[]>([]),
    members = $state<Member[]>([]),
    cycles = $state<Choice[]>([]),
    modules = $state<Choice[]>([]);
  let error = $state(""),
    ready = $state(false),
    search = $state(""),
    parents = $state<Choice[]>([]);
  let draft = $state<DraftProperties>({});
  const root = $derived(base + "projects/" + project.id + "/");
  let searchRequest = 0;
  onMount(() => {
    draft = { ...initial };
    let active = true;
    Promise.all([
      get<Choice[]>(root + "states/"),
      get<Choice[]>(root + "issue-labels/"),
      get<Member[]>(root + "members/"),
      project.cycle_view ? get<Choice[]>(root + "cycles/") : [],
      project.module_view ? get<Choice[]>(root + "modules/") : [],
    ])
      .then(([s, l, m, c, g]) => {
        if (!active) return;
        states = s;
        labels = l;
        members = m;
        cycles = c;
        modules = g;
        ready = true;
      })
      .catch((e) => {
        if (active) error = e.message;
      });
    return () => {
      active = false;
      searchRequest++;
    };
  });
  function select(field: keyof DraftProperties, event: Event) {
    const control = event.currentTarget as HTMLSelectElement | HTMLInputElement;
    const value =
      control instanceof HTMLSelectElement && control.multiple
        ? Array.from(control.selectedOptions, (option) => option.value)
        : control.value || null;
    draft = { ...draft, [field]: value };
    changed({ [field]: value });
  }
  async function searchParent() {
    const revision = ++searchRequest;
    try {
      const items = await get<Choice[]>(
        root + "search-issues/?search=" + encodeURIComponent(search.trim()),
      );
      if (revision === searchRequest) parents = items;
    } catch (e) {
      if (revision === searchRequest)
        error = e instanceof Error ? e.message : t("error");
    }
  }
</script>

{#if error}<p role="alert">{error}</p>{/if}
{#if ready}
  <fieldset class="draft-fields">
    <legend>{t("common.properties")}</legend>
    <label
      >{t("state")}<select
        aria-label={t("state")}
        name="state_id"
        value={draft.state_id || ""}
        onchange={(e) => select("state_id", e)}
        ><option value="">{t("none")}</option>{#each states as row}<option
            value={row.id}>{row.name}</option
          >{/each}</select
      ></label
    >
    <label
      >{t("assignees")}<select
        aria-label={t("assignees")}
        name="assignee_ids"
        multiple
        onchange={(e) => select("assignee_ids", e)}
        >{#each members.filter((m) => m.role >= 15) as row}<option
            selected={draft.assignee_ids?.includes(row.member.id)}
            value={row.member.id}>{row.member.display_name}</option
          >{/each}</select
      ></label
    >
    <label>{bt("notifyRecipients")}<select name="notify_ids" multiple onchange={e=>select("notify_ids",e)}>
      {#each members.filter(m=>m.role>=15) as row}<option value={row.member.id} selected={draft.notify_ids?.includes(row.member.id)}>{row.member.display_name}</option>{/each}
      {#each (draft.notify_ids??[]).filter(id=>!members.some(m=>m.role>=15&&m.member.id===id)) as id}<option value={id} selected>{t("unknown_user")}</option>{/each}
    </select></label>
    {#if labels.length}<label
        >{t("labels")}<select
          name="label_ids"
          multiple
          onchange={(e) => select("label_ids", e)}
          >{#each labels as row}<option
              value={row.id}
              selected={draft.label_ids?.includes(row.id)}>{row.name}</option
            >{/each}</select
        ></label
      >{/if}
    <label
      >{t("start_date")}<input
        type="date"
        name="start_date"
        max={draft.target_date || undefined}
        value={draft.start_date || ""}
        onchange={(e) => select("start_date", e)}
      /></label
    >
    <label
      >{t("due_date")}<input
        type="date"
        name="target_date"
        min={draft.start_date || undefined}
        value={draft.target_date || ""}
        onchange={(e) => select("target_date", e)}
      /></label
    >
    {#if cycles.length}<label
        >{t("sidebar.cycles")}<select
          name="cycle_id"
          value={draft.cycle_id || ""}
          onchange={(e) => select("cycle_id", e)}
          ><option value="">{t("none")}</option>{#each cycles as row}<option
              value={row.id}>{row.name}</option
            >{/each}</select
        ></label
      >{/if}
    {#if modules.length}<label
        >{t("sidebar.modules")}<select
          name="module_ids"
          multiple
          onchange={(e) => select("module_ids", e)}
          >{#each modules as row}<option
              value={row.id}
              selected={draft.module_ids?.includes(row.id)}>{row.name}</option
            >{/each}</select
        ></label
      >{/if}
    <details>
      <summary>{t("common.parent")}</summary>
      <input
        type="search"
        aria-label={t("issue_list_preview.search")}
        bind:value={search}
        oninput={searchParent}
        onfocus={searchParent}
      />
      <select
        aria-label={t("common.parent")}
        name="parent_id"
        value={draft.parent_id || ""}
        onchange={(e) => select("parent_id", e)}
        ><option value="">{t("none")}</option
        >{#if draft.parent_id && !parents.some((p) => p.id === draft.parent_id)}<option
            value={draft.parent_id}>{draft.parent_id}</option
          >{/if}{#each parents as row}<option value={row.id}>{row.name}</option
          >{/each}</select
      >
    </details>
  </fieldset>
{/if}
