<script lang="ts">
  import { t } from "../surface";
  import IssueStateBadge from "./IssueStateBadge.svelte";
  import IssuePriority from "./IssuePriority.svelte";
  import IssuePeople from "./IssuePeople.svelte";
  import { issueDate, type WorkItem, type IssueState, type IssueMember, type IssueLabel } from "./presentation";
  let {
    items,
    identifier,
    states,
    members,
    href,
    archived = false,
    grouped = false,
    byState = false,
    labels = [], startColumn = false, labelsColumn = false,
  }: {
    items: WorkItem[];
    identifier: string | ((item:WorkItem)=>string);
    states: IssueState[];
    members: IssueMember[];
    href: (item: WorkItem) => string;
    archived?: boolean;
    grouped?: boolean;
    byState?:boolean;
    labels?: IssueLabel[]; startColumn?: boolean; labelsColumn?: boolean;
  } = $props();
  let collapsed = $state<string[]>([]);
  const groups = $derived.by(() => {
    if (!grouped || !byState) return [{ id: "", state: undefined, rows: items }];
    const buckets = new Map<string, WorkItem[]>();
    for (const state of states) buckets.set(state.id, []);
    for (const item of items) {
      const rows = buckets.get(item.state_id) ?? [];
      rows.push(item);
      buckets.set(item.state_id, rows);
    }
    return [...buckets]
      .filter(([, rows]) => rows.length)
      .map(([id, rows]) => ({ id, state: states.find((state) => state.id === id), rows }));
  });
  function toggle(id: string) {
    collapsed = collapsed.includes(id) ? collapsed.filter((old) => old !== id) : [...collapsed, id];
  }
  const byId = $derived(new Map(states.map((state) => [state.id, state])));
</script>
<div class="issue-table-scroll">
  <table class="issue-table" aria-label={t(archived ? "archives" : "work_items")}>
    <colgroup><col class="c-key"/><col class="c-title"/><col class="c-state"/><col class="c-priority"/><col class="c-owner"/><col class="c-date"/>{#if startColumn}<col class="c-date"/>{/if}{#if labelsColumn}<col/>{/if}</colgroup>
    <thead><tr>
      <th scope="col" class="issue-key-heading">ID</th><th scope="col">{t("title")}</th><th scope="col">{t("state")}</th>
      <th scope="col">{t("priority")}</th><th scope="col">{t("assignee")}</th><th scope="col">{t(archived?"archive":"due_date")}</th>{#if startColumn}<th scope="col">{t("start_date")}</th>{/if}{#if labelsColumn}<th scope="col">{t("labels")}</th>{/if}
    </tr></thead>
    {#each groups as group (group.id)}<tbody>
      {#if grouped}<tr class="issue-group"><th colspan={6+Number(startColumn)+Number(labelsColumn)} scope="rowgroup"><button type="button" aria-expanded={!collapsed.includes(group.id)} onclick={()=>toggle(group.id)}><span aria-hidden="true">{collapsed.includes(group.id)?"›":"⌄"}</span>{#if group.state}<IssueStateBadge state={group.state}/>{:else}{t("default_global_view.all_issues")}{/if}<span class="issue-count">{group.rows.length}</span></button></th></tr>{/if}
      {#if !collapsed.includes(group.id)}{#each group.rows as item (item.id)}
      {@const key=typeof identifier==="string"?identifier:identifier(item)}
      <tr>
        <td class="issue-key">{key}-{item.sequence_id}</td>
        <th scope="row" class="issue-row-title"><a data-plane-nav href={href(item)} aria-label={key+"-"+item.sequence_id+" · "+item.name}>{item.name}</a></th>
        <td class="issue-cell-state"><span class="issue-mobile-label">{t("state")}</span><IssueStateBadge state={byId.get(item.state_id)}/></td>
        <td><span class="issue-mobile-label">{t("priority")}</span><IssuePriority priority={item.priority}/></td>
        <td><span class="issue-mobile-label">{t("assignee")}</span><IssuePeople ids={item.assignee_ids} {members}/></td>
        <td class="issue-date"><span class="issue-mobile-label">{t(archived?"archive":"due_date")}</span>{issueDate(archived ? item.archived_at : item.target_date, document.documentElement.lang)}</td>
        {#if startColumn}<td class="issue-date"><span class="issue-mobile-label">{t("start_date")}</span>{issueDate(item.start_date,document.documentElement.lang)}</td>{/if}
        {#if labelsColumn}<td><span class="issue-mobile-label">{t("labels")}</span>{labels.filter(label=>item.label_ids?.includes(label.id)).map(label=>label.name).join(", ") || "—"}</td>{/if}
      </tr>
    {/each}{/if}</tbody>{/each}
  </table>
</div>
