<script lang="ts">
  import ConfigurationForm from "$lib/ConfigurationForm.svelte";
  import AuthenticationMethods from "$lib/AuthenticationMethods.svelte";
  import { fieldsBySection } from "$lib/configuration";
  import { t } from "$lib/i18n";
  import type { PageProps } from "./$types";
  let { data }: PageProps = $props();
  const titles = { authentication: t("instance_settings.authentication"), email: t("email"), image: "Unsplash", ai: "AI" };
</script>
<svelte:head><title>{titles[data.section]} · Plane</title></svelte:head>
<h1 class="text-h5-semibold">{titles[data.section]}</h1>
{#key data.section}
  {#if data.section === "authentication"}<AuthenticationMethods config={data.config} />
  {:else}<ConfigurationForm config={data.config} fields={fieldsBySection[data.section]} smtp={data.section === "email"} />{/if}
{/key}
