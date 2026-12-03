<script lang="ts">
  import { t, type Boot } from "./surface";
  import { loadAdminScreen } from "./auth/client";
  import Credentials from "./auth/Credentials.svelte";
  import "../css/admin.css";
  import Settings from "./admin/Settings.svelte";

  let { boot }: { boot: Boot } = $props();
  let result = $state(Promise.resolve().then(() => boot.screen === "not-found" ? null : loadAdminScreen()));
</script>
<div class="plane-admin plane-original">
{#await result}
  <main><p role="status">{t("loading")}</p></main>
{:then state}
  {#if !state}
    <main class="mx-auto max-w-xl space-y-4 p-8"><h1 class="text-h5-semibold">{t("instance_settings.load_error")}</h1><button class="rounded border border-strong px-3 py-2" onclick={() => location.reload()}>{t("common.retry")}</button></main>
  {:else if state.screen === "profile"}
    <Settings {boot} user={state.user} />
  {:else}
    <main class="admin-auth mx-auto flex min-h-dvh max-w-md flex-col justify-center gap-5 p-6"><Credentials guard="admin" setup={state.screen === "setup"} /></main>
  {/if}
{:catch}
  <main>
    <p role="alert">{t("instance_settings.load_error")}</p>
    <button type="button" onclick={() => result = loadAdminScreen()}>{t("common.retry")}</button>
  </main>
{/await}
</div>
