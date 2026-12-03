<script lang="ts">
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  type Candidate = {
    id: string;
    name: string;
    sequence_id: number;
    project__identifier: string;
  };
  let {
    base,
    issue,
    kind,
    title,
    select,
    close,
  }: {
    base: string;
    issue: string;
    kind: "parent" | "sub_issue" | "issue_relation";
    title: string;
    select: (id: string, relation: string) => Promise<void>;
    close: () => void;
  } = $props();
  let search = $state(""),
    options = $state<Candidate[]>([]),
    relation = $state("relates_to");
  let loading = $state(true),
    saving = $state(false),
    failed = $state(false),
    attempt = $state(0);
  const kinds = [
    "relates_to",
    "duplicate",
    "blocked_by",
    "blocking",
    "start_before",
    "start_after",
    "finish_before",
    "finish_after",
  ];
  $effect(() => {
    void attempt;
    const params = new URLSearchParams({
      search,
      issue_id: issue,
      [kind]: "true",
      workspace_search: String(kind === "issue_relation"),
    });
    let active = true;
    loading = true;
    failed = false;
    const timer = setTimeout(async () => {
      try {
        const rows: Candidate[] = await apiRequest(
          "web",
          base + "search-issues/?" + params,
        );
        if (active) options = rows;
      } catch {
        if (active) {
          failed = true;
          options = [];
        }
      } finally {
        if (active) loading = false;
      }
    }, 130);
    return () => {
      active = false;
      clearTimeout(timer);
    };
  });
  async function choose(id: string) {
    saving = true;
    failed = false;
    try {
      await select(id, relation);
      close();
    } catch {
      failed = true;
    } finally {
      saving = false;
    }
  }
</script>

<ProjectDialog {title} {close}>
  <div class="issue-picker">
    {#if kind === "issue_relation"}<label
        >{t("common.relations")}<select bind:value={relation} disabled={saving}
          >{#each kinds as value}<option {value}
              >{t("issue.relation." + value)}</option
            >{/each}</select
        ></label
      >{/if}
    <label
      >{t("search")}<input
        type="search"
        name="related_issue_search"
        bind:value={search}
        autocomplete="off"
        disabled={saving}
      /></label
    >
    {#if loading}<p role="status">{t("loading")}</p>
    {:else}<div class="issue-candidates">
        {#each options as row (row.id)}
          <button disabled={saving} onclick={() => choose(row.id)}
            ><small>{row.project__identifier}-{row.sequence_id}</small
            >{row.name}</button
          >
        {:else}{#if !failed}<p>
              {t("common.search.no_results.title")}
            </p>{/if}{/each}
      </div>{/if}
    {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>
      <button onclick={() => attempt++}>{t("common.retry")}</button>{/if}
  </div>
</ProjectDialog>

<style>
  .issue-picker {
    padding: 1rem;
    display: grid;
    gap: 0.75rem;
  }
  .issue-picker label {
    display: grid;
    gap: 0.25rem;
  }
  .issue-picker input,
  .issue-picker select {
    padding: 0.4rem 0.6rem;
    border: 1px solid var(--border-strong);
    border-radius: 5px;
    background: var(--bg-surface-1);
    color: inherit;
    font: inherit;
  }
  .issue-candidates {
    max-height: 42vh;
    overflow: auto;
    display: grid;
  }
  .issue-candidates button {
    display: flex;
    align-items: center;
    gap: 0.65rem;
    background: transparent;
    color: inherit;
    text-align: left;
    border: 0;
    border-radius: 4px;
    padding: 0.4rem 0.55rem;
  }
  .issue-candidates button:hover,
  .issue-candidates button:focus-visible {
    background: var(--bg-layer-1);
  }
  small {
    color: var(--txt-tertiary);
    white-space: nowrap;
  }
</style>
