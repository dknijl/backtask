<script lang="ts">
  import { t } from "../surface";
  import DocumentPreview from "./DocumentPreview.svelte";

  let { name, href, downloadHref = href }: { name: string; href: string; downloadHref?: string } = $props();
  let open = $state(false);
</script>

<button type="button" class="preview-trigger" aria-haspopup="dialog" aria-label={t("preview")+" · "+name} onclick={()=>open=true}>{t("preview")}</button>
{#if open}
  <DocumentPreview {name} {href} {downloadHref} close={()=>open=false}/>
{/if}

<style>
  .preview-trigger{border:1px solid var(--border-subtle);border-radius:.35rem;background:var(--bg-surface-1);color:var(--txt-primary);padding:.3rem .6rem;font:inherit;cursor:pointer;white-space:nowrap}
  .preview-trigger:hover{background:var(--bg-layer-2)}
</style>
