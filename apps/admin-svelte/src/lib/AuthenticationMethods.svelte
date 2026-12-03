<script lang="ts">
  import { untrack } from "svelte";
  import { base } from "$app/paths";
  import { methodKeys, providerFields, providers, saveConfiguration, type Values, type Provider } from "./configuration";
  import { t } from "./i18n";
  import type { TInstanceAuthenticationMethodKeys } from "@plane/types";

  let { config }: { config: Values } = $props();
  let values = $state(untrack(() => ({...config})));
  let pending = $state(false);
  let feedback = $state("");
  const methods = [
    { key: "ENABLE_SIGNUP", label: t("instance_settings.allow_signup") },
    { key: "ENABLE_EMAIL_PASSWORD", label: t("password") },
    { key: "ENABLE_MAGIC_LINK_LOGIN", label: t("auth.common.unique_code.label") },
    ...Object.entries(providers).map(([slug, label]) => ({ key: `IS_${slug.toUpperCase()}_ENABLED` as TInstanceAuthenticationMethodKeys, label, slug: slug as Provider })),
  ] as const;
  async function toggle(key: TInstanceAuthenticationMethodKeys) {
    if (pending) return;
    if (key !== "ENABLE_SIGNUP" && values[key] === "1" && !methodKeys.some(k => k !== key && values[k] === "1")) {
      feedback = t("instance_settings.last_method");
      return;
    }
    pending = true;
    try {
      Object.assign(values, await saveConfiguration({[key]: values[key] === "1" ? "0" : "1"}));
      feedback = t("instance_settings.saved");
    } catch { feedback = t("something_went_wrong_please_try_again"); }
    finally { pending = false; }
  }
</script>
{#each methods as method (method.key)}
  <div class="flex items-center justify-between gap-4 border-b border-subtle pb-3">
    <span>{method.label}</span>
    <div class="flex items-center gap-4">
      {#if "slug" in method}
        <a class="text-accent-primary" href={base + "/authentication/" + method.slug + "/"}>{t("settings")}</a>
      {/if}
      <button type="button" role="switch" aria-checked={values[method.key] === "1"} aria-label={method.label}
        class="rounded border border-strong px-3 py-1" disabled={pending || ("slug" in method && values[method.key] !== "1" && providerFields(method.slug).some(field => field.required && !values[field.key]))}
        onclick={() => toggle(method.key)}>{t(values[method.key] === "1" ? "common.enabled" : "common.disabled")}</button>
    </div>
  </div>
{/each}
<p role="status">{feedback}</p>
