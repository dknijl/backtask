<script lang="ts">
  import { onMount } from "svelte";
  import { get, workspaceApi, type Project } from "./client";
  import { t } from "../surface";
  import Icon from "../navigation/Icon.svelte";
  let { slug, role }: { slug: string; role: number } = $props();
  let saved = $state<Record<string, boolean>>({}),
    ready = $state(false),
    joined = $state(false),
    team = $state(false),
    error = $state("");
  const storageKey = $derived("quickstart-guide-" + slug);
  const cards = $derived([
    {
      key: "create_project",
      flag: "projects",
      icon: "Projects",
      done: joined,
      href: "/" + slug + "/projects/?create=1",
      enabled: role >= 15,
    },
    {
      key: "invite_team",
      flag: "visited_members",
      icon: "Members",
      done: team,
      href: "/" + slug + "/settings/members/",
      enabled: role === 20,
    },
    {
      key: "configure_workspace",
      flag: "visited_workspace",
      icon: "Settings",
      done: saved.visited_workspace,
      href: "/" + slug + "/settings/",
      enabled: role === 20,
    },
    {
      key: "personalize_account",
      flag: "visited_profile",
      icon: "User",
      done: saved.visited_profile,
      href: "/settings/profile/general/",
      enabled: true,
    },
  ]);
  function mark(key: string) {
    saved = { ...saved, [key]: true };
    try {
      localStorage.setItem(storageKey, JSON.stringify(saved));
    } catch {}
  }
  onMount(async () => {
    try {
      saved = JSON.parse(localStorage.getItem(storageKey) || "{}");
    } catch {}
    const base = workspaceApi(slug);
    try {
      const [workspace, projects] = await Promise.all([
        get<{ total_members: number }>(base),
        get<Project[]>(base + "projects/"),
      ]);
      joined = projects.some((p) => p.member_role && !p.archived_at);
      team = workspace.total_members >= 2;
      ready = true;
    } catch (e) {
      error = e instanceof Error ? e.message : t("error");
    }
  });
</script>

{#if error}<p role="alert">{error}</p>{/if}
{#if ready && !saved.hide && !(joined && team)}
  <section class="quick-start">
    <header>
      <h3>{t("home.empty.quickstart_guide")}</h3>
      <button class="quiet" onclick={() => mark("hide")}
        >× {t("home.empty.not_right_now")}</button
      >
    </header>
    <div class="quick-cards">
      {#each cards as card}<article>
          <Icon name={card.icon} />
          <h3>{t("home.empty." + card.key + ".title")}</h3>
          <p>{t("home.empty." + card.key + ".description")}</p>
          {#if card.done}<span aria-label={t("common.done")}>✓</span
            >{:else if card.enabled}<a
              data-plane-nav
              href={card.href}
              onclick={() => mark(card.flag)}
              >{t("home.empty." + card.key + ".cta")}</a
            >{/if}
        </article>{/each}
    </div>
  </section>
{/if}
