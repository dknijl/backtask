<script lang="ts">
  import Icon from "../navigation/Icon.svelte";
  import { t } from "../surface";
  import { assigneeNames, type IssueMember } from "./presentation";
  let { ids = [], members }: { ids?: string[]; members: IssueMember[] } = $props();
  const names = $derived(assigneeNames(ids, members));
  const display = $derived(names.map((name) => name ?? t("unknown_user")).join(", "));
</script>
{#if names.length}
  <span class="issue-people" title={display}>
    <span class="issue-avatar" class:unknown={!names[0]} aria-hidden="true">{#if names[0]}{[...names[0]][0]}{:else}<Icon name="User" size={13}/>{/if}</span><span>{display}</span>
  </span>
{:else}<span class="issue-muted">{t("no_assignee")}</span>{/if}
