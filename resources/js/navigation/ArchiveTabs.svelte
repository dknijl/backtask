<script lang="ts">
  import { getContext } from "svelte";
  import { t } from "../surface";
  import { projectTabs, type NavProject } from "./project";
  let { base, current }: { base: string; current: string } = $props();
  const shell = getContext<{ project: () => NavProject | undefined }>("plane-project-navigation");
  const available = $derived(
    projectTabs(shell?.project()).filter((tab) => ["issues", "cycles", "modules"].includes(tab.path))
  );
</script>
<nav class="collection-tabs archive-tabs" aria-label={t("archives")}>
  {#each available as section}<a data-plane-nav aria-current={current===section.path?"page":undefined} href={base+"archives/"+section.path+"/"}>{t(section.key)}</a>{/each}
</nav>
