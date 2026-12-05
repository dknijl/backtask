<script lang="ts">
  import type { Account } from "../auth/client";
  import { t, type Boot } from "../surface";
  import AdminShell from "./AdminShell.svelte";
  import WorkspaceSettings from "./WorkspaceSettings.svelte";
  import WorkspaceCreate from "../workspace/WorkspaceCreate.svelte";
  import ProviderSettings from "./ProviderSettings.svelte";
  import GeneralForm from "./GeneralForm.svelte";
  import ConfigurationForm from "./ConfigurationForm.svelte";
  import AuthenticationMethods from "./AuthenticationMethods.svelte";
  import {
    adminRequest,
    loadConfiguration,
    fieldsBySection,
    providers,
    type Provider,
  } from "./configuration";

  let { boot, user }: { boot: Boot; user: Account } = $props();
  const base = $derived(boot.adminPath ?? "/god-mode");
  const section = $derived(boot.section ?? "general");
  const provider = $derived(
    boot.provider && Object.hasOwn(providers, boot.provider) ? (boot.provider as Provider) : null
  );
  const sections = {
    general: "common.general",
    authentication: "instance_settings.authentication",
    email: "email",
    workspace: "workspaces",
    ai: "AI",
    image: "instance_settings.images",
  };
  const label = (key: string) => (key === "AI" ? key : t(key));
  const title = $derived(
    section === "workspace/create"
      ? t("create_workspace")
      : provider
        ? providers[provider] + " · " + t("instance_settings.authentication")
        : section === "image" ? "Unsplash" : label(sections[section as keyof typeof sections] ?? "settings")
  );
  let attempt = $state(0);
  const data = $derived.by(() => {
    // Reading the retry count starts a new load while retaining the chosen section.
    void attempt;
    if (section === "general")
      return Promise.all([adminRequest("/api/instances/"), adminRequest("/api/instances/admins/")]).then(([{instance}, admins]) => ({ general: instance, config: {}, email:admins[0]?.user_detail?.email ?? "" }));
    return loadConfiguration().then((config) => ({ general: null, config, email:"" }));
  });
</script>
<svelte:head><title>{title} · Backtask</title></svelte:head>
<AdminShell {base} section={section.split("/")[0]} adminEmail={user.email} providerName={provider ? providers[provider] : ""}>
    {#if section === "workspace/create"}
      <WorkspaceCreate adminBase={base} />
    {:else}
    {#await data}
      <p role="status">{t("loading")}</p>
    {:then state}
      {#if state.general}
        <GeneralForm settings={{instance: state.general, contactEmail: state.email}} />
      {:else}
        {#if !provider}<h1 class="text-h5-semibold">{title}</h1>{/if}
        {#if provider}
          <ProviderSettings config={state.config} {provider} {base} />
        {:else if section === "workspace"}
          <WorkspaceSettings config={state.config} {base} />
        {:else if section === "authentication"}
          <AuthenticationMethods config={state.config} {base} />
        {:else if section === "ai" || section === "image" || section === "email"}
          <ConfigurationForm config={state.config} fields={fieldsBySection[section]} smtp={section === "email"} />
        {/if}
      {/if}
    {:catch}
      <p role="alert">{t("instance_settings.load_error")}</p>
      <button type="button" onclick={() => attempt++}>{t("common.retry")}</button>
    {/await}
    {/if}
</AdminShell>
