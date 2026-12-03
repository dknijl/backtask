<script lang="ts">
  import { untrack } from "svelte";
  import { lastAuthMethod, providerConfigured, providers, saveConfiguration, type Values, type Provider } from "./configuration";
  import { t } from "../surface";
  import ProviderSwitch from "./ProviderSwitch.svelte";
  import ProviderLogo from "./ProviderLogo.svelte";

  let { config, base }: { config: Values; base: string } = $props();
  let values = $state(untrack(() => ({ ...config })));
  let pending = $state(false);
  let feedback = $state("");
  const methods = [
    { key: "ENABLE_EMAIL_PASSWORD", label: t("password"), provider: null },
    { key: "ENABLE_MAGIC_LINK_LOGIN", label: t("auth.common.unique_code.label"), provider: null },
    ...Object.entries(providers).map(([slug, label]) => ({ key: `IS_${slug.toUpperCase()}_ENABLED`, label, provider: slug as Provider })),
  ];
  async function toggle(key: string) {
    if (pending) return;
    if (lastAuthMethod(key, values)) { feedback = t("instance_settings.last_method"); return; }
    pending = true;
    try {
      Object.assign(values, await saveConfiguration({ [key]: values[key] === "1" ? "0" : "1" }));
      feedback = t("instance_settings.saved");
    } catch { feedback = t("something_went_wrong_please_try_again"); }
    finally { pending = false; }
  }
</script>
<div class="provider-methods">
  <div class="provider-method"><strong>{t("instance_settings.allow_signup")}</strong><ProviderSwitch checked={values.ENABLE_SIGNUP === "1"} disabled={pending} label={t("instance_settings.allow_signup")} onclick={() => toggle("ENABLE_SIGNUP")}/></div>
  <h2>{t("instance_settings.authentication")}</h2>
  {#each methods as method (method.key)}
    {@const configured = !method.provider || providerConfigured(method.provider, values)}
    <div class="provider-method">
      {#if method.provider}<ProviderLogo provider={method.provider}/>{:else}<span class="provider-logo" aria-hidden="true">{method.key === "ENABLE_EMAIL_PASSWORD" ? "✱" : "✉"}</span>{/if}
      <div><strong>{method.label}</strong><p>{method.provider ? method.label + " · " + t("auth.common.login") : method.key === "ENABLE_EMAIL_PASSWORD" ? t("auth.sign_in.header.step.password.sub_header") : t("auth.common.sign_in_with_unique_code")}</p></div>
      <div class="provider-controls">
        {#if method.provider}<a class="provider-link" href={base + "/authentication/" + method.provider + "/"}>{t(configured ? "sso.providers.configure.update" : "sso.providers.configure.create")}</a>{/if}
        {#if configured || values[method.key] === "1"}<ProviderSwitch checked={values[method.key] === "1"} label={method.label} disabled={pending} onclick={() => toggle(method.key)}/>{/if}
      </div>
    </div>
  {/each}
  <p role="status">{feedback}</p>
</div>
