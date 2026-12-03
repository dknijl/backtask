<script lang="ts">
  import Icon from "../navigation/Icon.svelte";
  import QuickStart from "./QuickStart.svelte";
  import WelcomeTour from "./WelcomeTour.svelte";
  import { onMount } from "svelte";
  import { t } from "../surface";
  import type { Account } from "../auth/client";
  import { get, write, workspaceApi, type Page } from "./client";
  let {
    slug,
    user,
    locale,
    role,
  }: { slug: string; user: Account; locale: string; role: number } = $props();
  interface Widget {
    key: string;
    is_enabled: boolean;
    sort_order: number;
  }
  interface Link {
    id: string;
    title: string;
    url: string;
  }
  interface Sticky {
    id: string;
    name: string;
    description_stripped: string;
  }
  interface Visit {
    id: string;
    entity_name: string;
    entity_identifier: string;
    visited_at: string;
    entity_data: {
      name: string;
      id: string;
      project_id?: string;
      project_identifier?: string;
      sequence_id?: number;
      identifier?: string;
    };
  }
  let widgets = $state<Widget[]>([]),
    links = $state<Link[]>([]),
    notes = $state<Sticky[]>([]),
    visits = $state<Visit[]>([]),
    error = $state(""),
    ready = $state(false);
  let edit = $state<Link | null>(null),
    title = $state(""),
    url = $state(""),
    linkDialog: HTMLDialogElement,
    prefs: HTMLDialogElement;
  let recentType = $state("");
  let recentRequest = 0;
  const base = $derived(workspaceApi(slug));
  const now = new Date();
  const titles: Record<string, string> = {
    quick_links: "home.quick_links.title_plural",
    recents: "home.recents.title",
    my_stickies: "stickies.title",
  };
  const fail = (e: unknown) => {
    error = e instanceof Error ? e.message : t("error");
  };
  async function loadRecents(filter: string) {
    const sequence = ++recentRequest;
    try {
      const result = await get<Visit[]>(
        base + "recent-visits/" + (filter ? "?entity_name=" + filter : ""),
      );
      if (sequence === recentRequest) visits = result;
    } catch (e) {
      if (sequence === recentRequest) fail(e);
    }
  }
  function ago(time: string) {
    const seconds = Math.max(0, (Date.now() - Date.parse(time)) / 1000);
    const units = [
      ["day", 86400],
      ["hour", 3600],
      ["minute", 60],
    ] as const;
    const [unit, divisor] = units.find(
      ([, interval]) => seconds >= interval,
    ) ?? ["second", 1];
    return new Intl.RelativeTimeFormat(locale, { numeric: "auto" }).format(
      -Math.floor(seconds / divisor),
      unit,
    );
  }
  async function load() {
    [widgets, links] = await Promise.all([
      get<Widget[]>(base + "home-preferences/"),
      get<Link[]>(base + "quick-links/"),
      loadRecents(recentType),
    ]);
    notes = (await get<Page<Sticky>>(base + "stickies/?per_page=8")).results;
    ready = true;
  }
  onMount(() => {
    load().catch(fail);
  });
  async function toggle(widget: Widget) {
    try {
      await write(base + "home-preferences/" + widget.key + "/", "PATCH", {
        is_enabled: !widget.is_enabled,
      });
      await load();
    } catch (e) {
      fail(e);
    }
  }
  function open(link: Link | null) {
    edit = link;
    title = link?.title ?? "";
    url = link?.url ?? "";
    linkDialog.showModal();
  }
  async function save() {
    try {
      await write(
        base + "quick-links/" + (edit ? edit.id + "/" : ""),
        edit ? "PATCH" : "POST",
        { title, url },
      );
      linkDialog.close();
      await load();
    } catch (e) {
      fail(e);
    }
  }
  async function remove() {
    if (!edit) return;
    try {
      await write(base + "quick-links/" + edit.id + "/", "DELETE");
      linkDialog.close();
      await load();
    } catch (e) {
      fail(e);
    }
  }
</script>

<header class="personal-bar">
  <h1>{t("sidebar.home")}</h1>
  <button class="quiet" onclick={() => prefs.showModal()}
    >{t("home.manage_widgets")}</button
  >
</header>
{#if error}<p role="alert">{error}</p>{/if}
<section class="dashboard-body">
  <div class="greeting">
    <h2>
      {t("good")}
      {t(
        now.getHours() < 12
          ? "morning"
          : now.getHours() < 18
            ? "afternoon"
            : "evening",
      )}, {user.first_name || user.display_name}
    </h2>
    <time
      >{new Intl.DateTimeFormat(locale, {
        dateStyle: "full",
        timeStyle: "short",
      }).format(now)}</time
    >
  </div>
  <QuickStart {slug} {role} />
  <div class="widget-grid">
    {#each widgets.filter((w) => w.is_enabled) as widget (widget.key)}<section
        class="widget"
      >
        <header>
          <h2>{t(titles[widget.key])}</h2>
          {#if widget.key === "quick_links"}<button
              class="quiet"
              onclick={() => open(null)}
              aria-label={t("home.quick_links.add")}>＋</button
            >{:else if widget.key === "my_stickies"}<a
              data-plane-nav
              href={"/" + slug + "/stickies/"}>{t("sidebar.stickies")} →</a
            >{:else if widget.key === "recents"}<select
              aria-label={t("home.recents.title")}
              bind:value={recentType}
              onchange={(event) => loadRecents(event.currentTarget.value)}
            >
              {#each [["", "all"], ["issue", "issues"], ["page", "pages"], ["project", "projects"]] as [key, title]}<option
                  value={key}>{t("home.recents.filters." + title)}</option
                >{/each}
            </select>{/if}
        </header>
        {#if widget.key === "quick_links"}{#each links as link}<div
              class="widget-line"
            >
              <a href={link.url} target="_blank" rel="noreferrer"
                >{link.title || link.url}</a
              ><button class="quiet" onclick={() => open(link)}
                >{t("edit")}</button
              >
            </div>{:else}<button class="empty-action" onclick={() => open(null)}
              >{t(
                "workspace_empty_state.home_widget_quick_links.title",
              )}</button
            >{/each}
        {:else if widget.key === "my_stickies"}{#each notes as note}<a
              data-plane-nav
              href={"/" + slug + "/stickies/"}
              >{note.name || note.description_stripped}</a
            >{:else}<a
              class="empty-action"
              data-plane-nav
              href={"/" + slug + "/stickies/"}
              >＋ {t("stickies.empty_state.general.primary_button.text")}</a
            >{/each}
        {:else}{#each visits as item}<a
              class="recent-link"
              data-plane-nav
              href={item.entity_name === "project"
                ? "/" +
                  slug +
                  "/projects/" +
                  item.entity_identifier +
                  "/issues/"
                : item.entity_name === "page"
                  ? "/" +
                    slug +
                    "/projects/" +
                    item.entity_data.project_id +
                    "/pages/" +
                    item.entity_identifier +
                    "/"
                  : "/" +
                    slug +
                    "/browse/" +
                    item.entity_data.project_identifier +
                    "-" +
                    item.entity_data.sequence_id +
                    "/"}
              ><Icon
                name={item.entity_name === "issue"
                  ? "WorkItems"
                  : item.entity_name === "page"
                    ? "Pages"
                    : "Projects"}
              /><small
                >{item.entity_data.identifier ||
                  item.entity_data.project_identifier}{item.entity_name ===
                "issue"
                  ? "-" + item.entity_data.sequence_id
                  : ""}</small
              ><strong>{item.entity_data.name}</strong><time
                datetime={item.visited_at}>{ago(item.visited_at)}</time
              ></a
            >{:else}<p class="muted">
              {t("home.recents.empty.default")}
            </p>{/each}{/if}
      </section>{/each}
  </div>
  {#if ready && !widgets.some((w) => w.is_enabled)}<div class="personal-empty">
      <div>
        <h2>{t("home.empty.widgets.title")}</h2>
        <p>{t("home.empty.widgets.description")}</p>
        <button onclick={() => prefs.showModal()}
          >{t("home.manage_widgets")}</button
        >
      </div>
    </div>{/if}
</section>
<dialog bind:this={prefs} class="personal-dialog">
  <h2>{t("home.manage_widgets")}</h2>
  {#each widgets as widget}<label class="check-line"
      ><input
        type="checkbox"
        checked={widget.is_enabled}
        onchange={() => toggle(widget)}
      />{t(titles[widget.key])}</label
    >{/each}
  <footer><button onclick={() => prefs.close()}>{t("close")}</button></footer>
</dialog>
<dialog bind:this={linkDialog} class="personal-dialog">
  <form
    onsubmit={(e) => {
      e.preventDefault();
      save();
    }}
  >
    <h2>{t("home.quick_links.title")}</h2>
    <label>{t("title")}<input bind:value={title} /></label><label
      >URL<input type="url" required bind:value={url} /></label
    >{#if error}<p role="alert">{error}</p>{/if}
    <footer>
      {#if edit}<button type="button" onclick={remove}>{t("delete")}</button
        >{/if}<button type="button" onclick={() => linkDialog.close()}
        >{t("cancel")}</button
      ><button class="primary">{t("save")}</button>
    </footer>
  </form>
</dialog>

<WelcomeTour
  {slug}
  {role}
  name={[user.first_name, user.last_name].filter(Boolean).join(" ") ||
    user.display_name ||
    user.email}
/>
