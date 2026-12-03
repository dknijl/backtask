<script lang="ts">
  import { onMount } from "svelte";
  import { t } from "../surface";
  import { sidebarWidth, resizeKey } from "./preferences";
  let { width = $bindable(250) }: { width: number } = $props();
  let drag: { id: number; x: number; width: number } | null = null;
  onMount(() => {
    width = sidebarWidth(localStorage.getItem("sidebarWidth"));
  });
  function save() {
    localStorage.setItem("sidebarWidth", String(width));
  }
  function key(e: KeyboardEvent) {
    if (e.altKey || e.ctrlKey || e.metaKey) return;
    const next = resizeKey(e.key, width);
    if (next !== undefined) {
      e.preventDefault();
      width = next;
      save();
    }
  }
  function down(e: PointerEvent & { currentTarget: HTMLElement }) {
    if (e.button !== 0) return;
    drag = { id: e.pointerId, x: e.clientX, width };
    e.currentTarget.setPointerCapture(e.pointerId);
    e.currentTarget.focus();
  }
  function move(e: PointerEvent) {
    if (drag && e.pointerId === drag.id) width = sidebarWidth(drag.width + e.clientX - drag.x);
  }
  function stop(e: PointerEvent) {
    if (drag && e.pointerId === drag.id) {
      drag = null;
      save();
    }
  }
</script>
<!-- svelte-ignore a11y_no_noninteractive_tabindex, a11y_no_noninteractive_element_interactions (interactive separator supports pointer and keyboard resizing) -->
<div class="sidebar-resize" role="separator" tabindex="0" aria-orientation="vertical" aria-label={t("aria_labels.projects_sidebar.resize_sidebar")} aria-valuemin={236} aria-valuemax={350} aria-valuenow={width}
  onkeydown={key} onpointerdown={down} onpointermove={move} onpointerup={stop} onlostpointercapture={stop} ondblclick={()=>{width=250;save();}}></div>
