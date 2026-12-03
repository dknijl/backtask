<script lang="ts">
  import { onMount } from "svelte";
  // oxlint-disable-next-line import/no-unassigned-import -- include the shared theme stylesheet in the app entry
  import "../app.css";

  let { children } = $props();

  onMount(() => {
    const system = matchMedia("(prefers-color-scheme: dark)");
    const syncTheme = () => {
      const saved = localStorage.getItem("theme");
      document.documentElement.dataset.theme =
        saved === "dark" || saved === "light" ? saved : system.matches ? "dark" : "light";
    };
    syncTheme();
    system.addEventListener("change", syncTheme);
    window.addEventListener("storage", syncTheme);
    return () => {
      system.removeEventListener("change", syncTheme);
      window.removeEventListener("storage", syncTheme);
    };
  });
</script>

{@render children()}
