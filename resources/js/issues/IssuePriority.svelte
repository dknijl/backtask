<script lang="ts">
  import Icon from "../navigation/Icon.svelte";
  import { t } from "../surface";
  import { priorities } from "./presentation";
  let { priority }: { priority: string } = $props();
</script>
<span class="issue-priority" data-priority={priority}>
  <span class="priority-symbol"><Icon name={"Priority-"+(priorities.some(p=>p===priority)?priority:"none")} size={14}/></span>
  {priorities.some(value=>value===priority) ? t(priority) : priority}
</span>

<style>
  .priority-symbol{display:flex;color:var(--txt-tertiary)}[data-priority=urgent] .priority-symbol{color:#ce543d}[data-priority=high] .priority-symbol{color:#da652c}[data-priority=medium] .priority-symbol{color:#eda934}[data-priority=low] .priority-symbol{color:#638bd1}
</style>
