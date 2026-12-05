<script lang="ts">
  import { untrack } from "svelte";
  import { t } from "../surface";
  import { lastAuthMethod, providerChanges, providerConfigured, providerDraft, providerFields, providers, saveConfiguration, type Values, type Provider } from "./configuration";
  import ProviderLogo from "./ProviderLogo.svelte";
  import ProviderSwitch from "./ProviderSwitch.svelte";

  let { config, provider, base }: { config: Values; provider: Provider; base: string } = $props();
  let saved = $state(untrack(() => ({ ...config })));
  let draft = $state(untrack(() => providerDraft(provider, config)));
  const name = $derived(providers[provider]);
  const fields = $derived(providerFields(provider));
  const sync = $derived("ENABLE_" + provider.toUpperCase() + "_SYNC");
  const key = $derived("IS_" + provider.toUpperCase() + "_ENABLED");
  const changes = $derived(providerChanges(provider, saved, draft));
  const dirty = $derived(Object.keys(changes).length > 0);
  const grouped = $derived(provider === "google" || provider === "github");
  const formUrl = $derived.by(() => {
    if (provider === "google") return "https://console.cloud.google.com/apis/credentials/oauthclient";
    if (provider === "github") return "https://github.com/settings/applications/new";
    if (provider === "gitlab") return "https://docs.gitlab.com/ee/integration/oauth_provider.html";
    try {
      const host = new URL(draft.GITEA_HOST || "https://gitea.com");
      if (["http:", "https:"].includes(host.protocol) && !host.username && !host.password) return host.origin + "/user/settings/applications";
    } catch { /* The host can be incomplete while it is being edited. */ }
    return "https://gitea.com/user/settings/applications";
  });
  let pending = $state(false);
  let status = $state("");
  let discard = $state<HTMLDialogElement>();

  async function write(values: Values, resetDraft = false) {
    if (pending) return;
    pending = true;
    status = "";
    try {
      Object.assign(saved, await saveConfiguration(values));
      if (resetDraft) draft = providerDraft(provider, saved);
      status = t("instance_settings.saved");
    } catch {
      status = t("something_went_wrong_please_try_again");
    } finally { pending = false; }
  }

  function toggle() {
    if (lastAuthMethod(key, saved)) { status = t("instance_settings.last_method"); return; }
    return write({ [key]: saved[key] === "1" ? "0" : "1" });
  }

  async function copy(field: HTMLInputElement) {
    try {
      if (navigator.clipboard?.writeText) await navigator.clipboard.writeText(field.value);
      else { field.focus(); field.select(); if (!document.execCommand("copy")) throw new Error("copy"); }
      status = t("copied_to_clipboard");
    } catch { status = t("common.clipboard_copy_failed"); }
  }

  function back(event: MouseEvent) {
    if (dirty) { event.preventDefault(); discard?.showModal(); }
  }

  function placeholder(field: string) {
    if (field.endsWith("_HOST")) return "https://" + provider + ".com";
    if (field.endsWith("_SECRET")) return saved[field] ? "••••••••" : "";
    if (field === "GITHUB_ORGANIZATION_ID") return "123456789";
    return provider === "google" ? "840195096245-example.apps.googleusercontent.com" : "70a44354520df8bd9bcd";
  }
</script>

{#snippet detail(kind: "origin_url" | "callback_url")}
  {@const label = t("sso.providers.oidc.setup_modal.web_details." + kind + ".label")}
  {@const value = kind === "origin_url" ? location.origin : location.origin + "/auth/" + provider + "/callback/"}
  <section class="provider-detail">
    <label for={kind}>{label}</label>
    <div class="provider-copy">
      <input id={kind} readonly {value} />
      <button type="button" aria-label={t("common.tooltip.copy_to_clipboard") + " · " + label} onclick={() => copy(document.getElementById(kind) as HTMLInputElement)} title={t("common.tooltip.copy_to_clipboard")}>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><rect x="8" y="8" width="12" height="13" rx="2"/><path d="M16 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h3"/></svg>
      </button>
    </div>
    <p>{t("sso.providers.oidc.setup_modal.web_details." + kind + ".description")} <a href={formUrl} target="_blank" rel="noreferrer">{name} OAuth</a></p>
  </section>
{/snippet}

<header class="provider-header"><ProviderLogo {provider}/><div><h1>{name}</h1><p>{name} · {t("auth.common.login")} / {t("auth.common.create_account")}</p></div>
  <ProviderSwitch label={name + " " + t("instance_settings.authentication")} checked={saved[key] === "1"}
    disabled={pending || (saved[key] !== "1" && !providerConfigured(provider, saved))} onclick={toggle}/>
</header>
<div class="provider-columns">
  <form onsubmit={(e) => { e.preventDefault(); if (dirty) void write(changes, true); }}>
    <h2>{name} → Backtask</h2>
    {#each fields.filter(field => field.type !== "checkbox") as field (field.key)}
      <div class="provider-field"><label for={field.key}>{t(field.label)}{#if field.required}<span aria-hidden="true"> *</span>{/if}</label>
        <input id={field.key} name={field.key} type={field.type ?? "text"} bind:value={draft[field.key]} disabled={pending}
          required={field.required && (field.type !== "password" || !saved[field.key])} placeholder={placeholder(field.key)}
          autocomplete={field.type === "password" ? "new-password" : "off"} />
        {#if field.key.endsWith("_HOST")}<p>例 <code>https://{provider}.com</code></p>
        {:else if field.key.includes("CLIENT")}<p><a href={provider === "google" ? (field.type === "password" ? "https://developers.google.com/identity/oauth2/web/guides/get-google-api-clientid" : "https://developers.google.com/identity/protocols/oauth2/javascript-implicit-flow#creatingcred") : formUrl} target="_blank" rel="noreferrer">{name} OAuth · {t(field.label)}</a></p>{/if}
      </div>
    {/each}
    <div class="provider-sync"><span>{name} · {t("instance_settings.sync")}</span>
      <ProviderSwitch checked={draft[sync] === "1"} label={t("instance_settings.sync")} disabled={pending} onclick={() => draft[sync] = draft[sync] === "1" ? "0" : "1"} /></div>
    <div class="provider-actions"><button class="provider-save" disabled={pending || !dirty}>{t(pending ? "saving" : "save_changes")}</button>
      <a class="provider-link" href={base + "/authentication/"} onclick={back}>{t("common.go_back")}</a></div>
  </form>
  <div class="provider-services"><h2>Backtask → {name}</h2>
    {#if grouped}<div class="provider-card">{@render detail("origin_url")}</div>{/if}
    <div class="provider-card">{#if grouped}<h3>▱ &nbsp; WEB</h3>{/if}{@render detail("callback_url")}</div>
  </div>
</div>
<p class="provider-status" role="status">{status}</p>
<dialog class="provider-dialog" bind:this={discard} aria-label={t("discard")}>
  <p>{t("project_settings.estimates.validation.unsaved_changes")}</p>
  <div class="provider-actions"><button type="button" class="provider-link" onclick={() => discard?.close()}>{t("cancel")}</button><a class="provider-save" href={base + "/authentication/"}>{t("discard")}</a></div>
</dialog>
