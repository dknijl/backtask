<script lang="ts">
  import { onMount, tick, type Snippet } from "svelte";
  import { t } from "../surface";
  let { close, children }: { close: () => void; children: Snippet } = $props();
  let pane = $state<HTMLElement>(null!);
  let mode = $state("side_peek");
  onMount(() => {
    pane.focus({ preventScroll: true });
    function escape(event: KeyboardEvent) {
      if (
        event.key === "Escape" &&
        !document.querySelector("dialog[open]") &&
        !(event.target instanceof HTMLSelectElement)
      ) {
        event.preventDefault();
        close();
      }
    }
    window.addEventListener("keydown", escape);
    return () => window.removeEventListener("keydown", escape);
  });
  async function changeMode(value: string) {
    mode = value;
    await tick();
    pane.focus({ preventScroll: true });
  }
</script>
<div class="issue-peek-layer" data-mode={mode}>
  <button tabindex="-1" class="issue-peek-outside" aria-label={t("common.close_peek_view")} onclick={close}></button>
  <section class="issue-peek" bind:this={pane} aria-label={t("common.details")} tabindex="-1">
    <div class="issue-peek-bar"><button class="issue-close" aria-label={t("common.close_peek_view")} onclick={close}>×</button>
      <select aria-label={t("common.toggle_peek_view_layout")} value={mode} onchange={e=>changeMode(e.currentTarget.value)}>
        {#each ["side_peek","modal","full_screen"] as value}<option {value}>{t("common."+value)}</option>{/each}
      </select></div>
    {@render children()}
  </section>
</div>
