<script lang="ts">
  import { onMount, type Snippet } from "svelte";
  import { t } from "../surface";
  let { title, close, children }: { title: string; close: () => void; children: Snippet } = $props();
  let modal= $state<HTMLDialogElement>(null!);
  onMount(() => {
    modal.showModal();
    modal.querySelector<HTMLInputElement>("input:not([type=checkbox])")?.focus();
  });
</script>
<dialog bind:this={modal} class="project-dialog" onclose={close} aria-label={title}>
  <header><h2>{title}</h2><button type="button" aria-label={t("close")} onclick={()=>modal.close()}>×</button></header>
  {@render children()}
</dialog>
