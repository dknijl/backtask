<script lang="ts">
  import { API_BASE_URL } from "@plane/constants";
  import { page } from "$app/state";
  import { providers, providerFields } from "$lib/configuration";
  import ConfigurationForm from "$lib/ConfigurationForm.svelte";
  import { t } from "$lib/i18n";
  import type { PageProps } from "./$types";
  let { data }: PageProps = $props();
  let origin = $derived(API_BASE_URL || page.url.origin);
</script>
<svelte:head><title>{providers[data.provider]} · Plane</title></svelte:head>
<h1 class="text-h5-semibold">{providers[data.provider]} · {t("instance_settings.authentication")}</h1>
<div class="admin-fields">
  <label>{t("sso.providers.oidc.setup_modal.web_details.origin_url.label")}<input readonly value={origin} /></label>
  <label>{t("sso.providers.oidc.setup_modal.web_details.callback_url.label")}<input readonly value={origin + "/auth/" + data.provider + "/callback/"} /></label>
</div>
{#key data.provider}
  <ConfigurationForm config={data.config} fields={providerFields(data.provider)} />
{/key}
