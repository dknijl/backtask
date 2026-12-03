<script lang="ts">
  import AdminShell from "$lib/AdminShell.svelte";
  import type { LayoutProps } from "./$types";
  let { data, children }: LayoutProps = $props();
</script>

<AdminShell adminEmail={data.adminEmail}>{@render children()}</AdminShell>
