<script lang="ts">
  import type { Readable } from "svelte/store";

  type Provider = { id: string; text: string; onClick: () => void; logo?: string };
  let { options }: { options: Readable<{ providers: Provider[]; compact: boolean; divider: string }> } = $props();
</script>

{#if $options.providers.length}
  <div class={"flex gap-3 " + ($options.compact ? "flex-wrap" : "flex-col")}>
    {#each $options.providers as provider (provider.id)}
      <button type="button" class="flex flex-1 items-center justify-center gap-2 rounded-md border border-strong px-3 py-2.5 text-body-sm-medium text-primary hover:bg-layer-1-hover"
        onclick={provider.onClick} title={provider.text} aria-label={provider.text}>
        {#if provider.logo}<img src={provider.logo} alt="" width="18" height="18" />{/if}
        {#if !$options.compact || !provider.logo}{provider.text}{/if}
      </button>
    {/each}
  </div>
  {#if $options.divider}
    <div class="mt-4 flex items-center gap-3 text-caption-sm-regular text-secondary">
      <hr class="flex-1 border-subtle" />{$options.divider}<hr class="flex-1 border-subtle" />
    </div>
  {/if}
{/if}
