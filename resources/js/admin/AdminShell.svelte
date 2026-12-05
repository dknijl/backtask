<script lang="ts">
  import type { Snippet } from "svelte";
  import SessionForm from "../auth/SessionForm.svelte";
  import { t } from "../surface";
  let { adminEmail, children, base, section, providerName = "" }: { adminEmail: string; children: Snippet; base: string; section: string; providerName?: string } = $props();
  const routes = [
    ["general", "common.general"],
    ["email", "email"],
    ["authentication", "instance_settings.authentication"],
    ["workspace", "workspaces"],
    ["ai", "AI"],
    ["image", "instance_settings.images"],
  ];
  let current = $derived(routes.find(([route]) => route === section)?.[1] ?? "settings");
  let menuOpen = $state(false);
  let menuButton = $state<HTMLButtonElement>();
  function toggleTheme() {
    const next = document.documentElement.dataset.theme === "dark" ? "light" : "dark";
    document.documentElement.dataset.theme = next;
    localStorage.setItem("theme", next);
  }

  function handleKey(event: KeyboardEvent) {
    if (event.key === "Escape" && menuOpen) {
      menuOpen = false;
      menuButton?.focus();
    }
  }
</script>

<svelte:window onkeydown={handleKey} />
<div class="flex min-h-dvh flex-col bg-surface-1 md:flex-row" data-admin-shell>
  <header class="flex h-header items-center gap-3 border-b border-subtle px-4 text-body-sm-regular md:hidden">
    <button
      bind:this={menuButton}
      type="button"
      class="rounded px-2 py-1 hover:bg-layer-1-hover"
      aria-label={t("instance_settings.menu")}
      aria-expanded={menuOpen}
      aria-controls="admin-sidebar"
      onclick={() => (menuOpen = !menuOpen)}
    >{t("instance_settings.menu")}</button>
    <span aria-hidden="true">/</span> {current === "AI" ? current : t(current)}
  </header>
  <aside id="admin-sidebar" aria-label={t("auth.instance_admin.title")} class="w-full flex-col border-subtle md:flex md:w-72 md:shrink-0 md:border-r" class:hidden={!menuOpen}>
    <div class="flex h-header items-center border-b border-subtle px-4 text-body-md-medium">{t("auth.instance_admin.title")}</div>
    <nav aria-label={t("settings")} class="flex flex-col gap-1 p-3 text-body-sm-medium">
      {#each routes as [route, label] (route)}
        <a href={base + "/" + route + "/"} aria-current={route === section ? "page" : undefined}
          class="rounded-md px-3 py-2 hover:bg-layer-1-hover aria-[current=page]:bg-layer-1-selected">{label === "AI" ? label : t(label)}</a>
      {/each}
    </nav>
    <div class="mt-auto space-y-2 border-t border-subtle p-4 text-body-sm-regular">
      <p class="truncate text-secondary">{adminEmail}</p>
      <a class="block text-accent-primary" href="/">{t("instance_settings.back")}</a>
      <button type="button" class="block py-1" onclick={toggleTheme}>{t("set_theme")}</button>
      <SessionForm guard="admin" action="/api/instances/admins/sign-out/" label={t("sign_out")}/>
    </div>
  </aside>
  <div class="min-w-0 flex-1">
    <header class="hidden h-header items-center gap-2 border-b border-subtle px-4 text-body-sm-regular text-secondary md:flex">
      {t("settings")} <span aria-hidden="true">/</span>
      {#if providerName}<a href={base + "/authentication/"}>{t(current)}</a><span aria-hidden="true">/</span><span aria-current="page">{providerName}</span>
      {:else}{current === "AI" ? current : t(current)}{/if}
    </header>
    <main class="mx-auto max-w-[1000px] space-y-6 px-4 py-6 md:px-8 md:py-8 2xl:max-w-[1200px]">
      {@render children()}
    </main>
  </div>
</div>
