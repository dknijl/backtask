<script lang="ts">
  import GeneralForm from "$lib/GeneralForm.svelte";
  import { t } from "$lib/i18n";
  import type { PageProps } from "./$types";
  let { data }: PageProps = $props();
</script>

<svelte:head><title>{t("general_settings")} · Plane</title></svelte:head>
{#key data.settings}<GeneralForm settings={data.settings} />{/key}
