<script lang="ts">
  import type { IssueState } from "./presentation";
  import Icon from "../navigation/Icon.svelte";
  import { t } from "../surface";
  let { state }: { state?: IssueState } = $props();
</script>
<span class="issue-state" style:--state-color={state?.color || "var(--issue-muted)"}>
  <span class="state-symbol"><Icon name={"State-"+(state?.group ?? "backlog")} size={14}/></span>{state?.name || t("none")}
</span>

<style>.state-symbol{display:flex;color:var(--state-color)}</style>
