<script lang="ts">
  // eslint-disable-next-line import/no-unassigned-import -- Vite includes the shared project collection stylesheet.
  import "../../css/project-content.css";
  import { t } from "../surface";
  let {
    kind,
    scope = "project",
    archived = false,
    create,
  }: {
    kind: "cycles" | "modules" | "views" | "pages" | "issues";
    scope?: "workspace" | "project";
    archived?: boolean;
    create?: () => void;
  } = $props();
  const images = import.meta.glob<string>("../../images/project-empty/*.webp", {
    query: "?url",
    import: "default",
    eager: true,
  });
  const imageBase = $derived("../../images/project-empty/" + (archived ? "empty-" : "") + kind);
  const subject=$derived(kind==="issues"?"work_items":kind);
  const copy = $derived(archived ? "workspace_empty_state.archive_" + subject : scope + "_empty_state." + subject);
</script>
<section class="project-empty">
  <div>
    <header><h2>{t(copy+".title")}</h2><p>{t(copy+".description")}</p></header>
    <img class="empty-light" src={images[imageBase+"-light.webp"]} alt="" />
    <img class="empty-dark" src={images[imageBase+"-dark.webp"]} alt="" />
    {#if create}<button type="button" class="project-primary" onclick={create}>{t(copy+".cta_primary")}</button>{/if}
  </div>
</section>
