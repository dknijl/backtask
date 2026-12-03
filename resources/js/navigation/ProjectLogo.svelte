<script lang="ts">
  import { projectEmoji, type Logo } from "./project";
  let { logo }: { logo?: Logo | null } = $props();
  const emoji = $derived(projectEmoji(logo));
</script>

{#if emoji}<span aria-hidden="true" class="nav-logo emoji">{emoji}</span>
{:else if logo?.in_use === "icon" && /^[a-z0-9_]+$/.test(logo.icon?.name ?? "")}
  <span
    aria-hidden="true"
    class="nav-logo symbol"
    style:color={logo.icon?.color}>{logo.icon?.name}</span
  >
{:else}<span aria-hidden="true" class="nav-logo placeholder"></span>{/if}

<style>
  @font-face {
    font-family: "Plane Project Symbols";
    src: url("../../fonts/navigation/material-symbols-rounded.woff2")
      format("woff2");
    font-style: normal;
    font-weight: 400;
    font-display: block;
  }
  .nav-logo {
    width: 16px;
    height: 16px;
    display: inline-grid;
    place-items: center;
    flex: none;
    line-height: 1;
  }
  .placeholder {
    border-radius: 3px;
    background: var(--bg-layer-1);
  }
  .symbol {
    font: 400 16px/1 "Plane Project Symbols";
    font-feature-settings: "liga";
    overflow: hidden;
    -webkit-font-smoothing: antialiased;
  }
</style>
