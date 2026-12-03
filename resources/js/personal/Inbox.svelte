<script lang="ts">
  import compactArt from "./art/inbox-list.svg?url";
  import detailArt from "./art/inbox-detail.svg?url";
  import Icon from "../navigation/Icon.svelte";
  import { onMount } from "svelte";
  import { t } from "../surface";
  import { get, write, workspaceApi, type Page } from "./client";
  let { slug }: { slug: string } = $props();
  interface Notice {
    id: string;
    title: string;
    data?: {
      issue?: {
        id: string;
        identifier: string;
        name: string;
        sequence_id: number;
      };
      issue_activity?: { issue_comment?: string; comment_id?: string|null };
    };
    triggered_by_details?: { display_name: string };
    message_stripped: string | null;
    created_at: string;
    read_at: string | null;
    archived_at: string | null;
    snoozed_till: string | null;
  }
  let notices = $state<Notice[]>([]),
    chosen = $state<Notice | null>(null),
    mentioned = $state(false),
    status = $state("inbox"),
    next = $state(""),
    error = $state(""),
    types = $state<string[]>([]),
    snoozeDays = $state("1"),
    customDate = $state(""),
    pending = $state(false);
  let generation = 0;
  const typeLabels = {
    created: "notification.filter.created",
    assigned: "notification.filter.assigned",
    watching: "notification.filter.subscribed",
  };
  const snoozePeriods = {
    "1": "1_day",
    "3": "3_days",
    "5": "5_days",
    "7": "1_week",
    "14": "2_weeks",
    custom: "custom",
  };
  const base = $derived(workspaceApi(slug) + "users/notifications/");
  const fail = (e: unknown) => {
    error = e instanceof Error ? e.message : t("error");
  };
  async function load(cursor = "") {
    const revision = ++generation;
    const search = new URLSearchParams({
      type: types.length ? types.join(",") : "all",
      per_page: "30",
      cursor: cursor || "30:0:0",
      mentioned: String(mentioned),
      archived: String(status === "archived"),
      snoozed: String(status === "snoozed"),
    });
    if (status === "unread") search.set("read", "false");
    const data = await get<Page<Notice>>(base + "?" + search);
    if (revision !== generation) return;
    notices = cursor ? [...notices, ...data.results] : data.results;
    next = data.next_page_results ? data.next_cursor : "";
  }
  async function choose(n: Notice) {
    try {
      chosen = n.read_at
        ? n
        : await write<Notice>(base + n.id + "/read/", "POST");
      window.dispatchEvent(new Event("plane:notice-updated"));
      await load();
    } catch (e) {
      fail(e);
    }
  }
  async function setState(kind: "archive" | "read" | "snooze") {
    if (!chosen || pending) return;
    pending = true;
    try {
      if (kind === "snooze") {
        chosen = await write<Notice>(base + chosen.id + "/", "PATCH", {
          snoozed_till: chosen.snoozed_till
            ? null
            : (snoozeDays === "custom"
                ? new Date(customDate)
                : new Date(Date.now() + Number(snoozeDays) * 86400000)
              ).toISOString(),
        });
      } else {
        const has = kind === "read" ? chosen.read_at : chosen.archived_at;
        chosen = await write<Notice>(
          base + chosen.id + "/" + kind + "/",
          has ? "DELETE" : "POST",
        );
      }
      window.dispatchEvent(new Event("plane:notice-updated"));
      await load();
      if (!notices.some((n) => n.id === chosen?.id)) chosen = null;
    } catch (e) {
      fail(e);
    } finally {
      pending = false;
    }
  }
  async function markAll() {
    try {
      await write(base + "mark-all-read/", "POST", {
        type: types.length ? types.join(",") : "all",
        mentioned,
        archived: status === "archived",
        snoozed: status === "snoozed",
      });
      window.dispatchEvent(new Event("plane:notice-updated"));
      await load();
    } catch (e) {
      fail(e);
    }
  }
  onMount(() => {
    load().catch(fail);
    return () => {
      generation++;
    };
  });
</script>

<header class="personal-bar inbox-header">
  <h1>
    <a data-plane-nav href={"/" + slug + "/"} aria-label={t("sidebar.home")}
      ><Icon name="ArrowLeft" /></a
    >
    {t("sidebar.inbox")}
  </h1>
  <div>
    <button
      class="quiet"
      aria-label={t("notification.options.mark_all_as_read")}
      title={t("notification.options.mark_all_as_read")}
      onclick={markAll}>✓✓</button
    ><button
      class="quiet"
      aria-label={t("notification.options.refresh")}
      title={t("notification.options.refresh")}
      onclick={() => load().catch(fail)}>↻</button
    >
  </div>
</header>
{#if error}<p role="alert">{error}</p>{/if}
<div class="inbox-grid" class:selected={Boolean(chosen)}>
  <section>
    <div class="personal-tabs">
      {#each [false, true] as tab}<button
          aria-pressed={mentioned === tab}
          onclick={() => {
            mentioned = tab;
            chosen = null;
            load().catch(fail);
          }}
          >{t(
            tab ? "notification.tabs.mentions" : "notification.tabs.all",
          )}</button
        >{/each}
      <select
        aria-label={t("notification.options.filters")}
        bind:value={status}
        onchange={() => {
          chosen = null;
          load().catch(fail);
        }}
        ><option value="inbox">{t("sidebar.inbox")}</option><option
          value="unread">{t("notification.options.show_unread")}</option
        ><option value="snoozed"
          >{t("notification.options.show_snoozed")}</option
        ><option value="archived"
          >{t("notification.options.show_archived")}</option
        ></select
      >
      <details class="inbox-type">
        <summary aria-label={t("common.filters")} title={t("common.filters")}
          ><Icon name="Preferences" /></summary
        >
        <div class="profile-options">
          {#each Object.entries(typeLabels) as [value, label]}<label
              ><input
                type="checkbox"
                {value}
                bind:group={types}
                onchange={() => {
                  chosen = null;
                  void load().catch(fail);
                }}
              />{t(label)}</label
            >{/each}
        </div>
      </details>
    </div>
    {#each notices as n}<button
        class="notice"
        onclick={() => choose(n)}
        class:unread={!n.read_at}
        ><strong
          >{#if n.data?.issue}{n.data.issue.identifier}-{n.data.issue
              .sequence_id}
            {n.data.issue.name} ·
          {/if}{n.title}</strong
        ><small>{new Date(n.created_at).toLocaleDateString()}</small></button
      >{:else}<div class="inbox-empty">
        <img width="96" src={compactArt} alt="" />{t(
          mentioned
            ? "workspace_empty_state.inbox_sidebar_mentions.title"
            : "workspace_empty_state.inbox_sidebar_all.title",
        )}
      </div>{/each}{#if next}<button onclick={() => load(next).catch(fail)}
        >{t("common.load_more")}</button
      >{/if}
  </section>
  <section>
    {#if chosen}<div class="notice-details">
        <button class="inbox-return" onclick={() => (chosen = null)}
          ><Icon name="ArrowLeft" /> {t("notification.label")}</button
        >
        <h2>{chosen.title}</h2>
        {#if chosen.data?.issue}<a
            data-plane-nav
            href={"/" +
              slug +
              "/browse/" +
              chosen.data.issue.identifier +
              "-" +
              chosen.data.issue.sequence_id +
              "/"+(chosen.data.issue_activity?.comment_id?"#comment-"+chosen.data.issue_activity.comment_id:"")}
            >{chosen.data.issue.identifier}-{chosen.data.issue.sequence_id}
            {chosen.data.issue.name}</a
          >{/if}
        <p>
          {chosen.data?.issue_activity?.issue_comment ||
            chosen.message_stripped}
        </p>
        {#if chosen.triggered_by_details}<small
            >{chosen.triggered_by_details.display_name}</small
          >{/if}
        <footer>
          <button onclick={() => setState("read")}
            >{t(
              chosen.read_at
                ? "notification.options.mark_unread"
                : "notification.options.mark_read",
            )}</button
          ><button onclick={() => setState("archive")}
            >{t(
              chosen.archived_at
                ? "notification.options.mark_unarchive"
                : "notification.options.mark_archive",
            )}</button
          >
          {#if !chosen.snoozed_till}<select
              aria-label={t("notification.snooze.modal.select_time")}
              bind:value={snoozeDays}
              >{#each Object.entries(snoozePeriods) as [days, label]}<option
                  value={days}>{t("notification.snooze." + label)}</option
                >{/each}</select
            >
            {#if snoozeDays === "custom"}<input
                type="datetime-local"
                aria-label={t("notification.snooze.modal.select_date")}
                bind:value={customDate}
              />{/if}
          {/if}
          <button
            disabled={pending ||
              (!chosen.snoozed_till &&
                snoozeDays === "custom" &&
                (!customDate || Date.parse(customDate) <= Date.now()))}
            onclick={() => setState("snooze")}
            >{t(
              chosen.snoozed_till
                ? "notification.options.mark_unsnooze"
                : "notification.options.mark_snooze",
            )}</button
          >
        </footer>
      </div>{:else}<div class="inbox-empty">
        <img width="144" src={detailArt} alt="" /><strong
          >{t("notification.empty_state.detail.title")}</strong
        >
        <p>{t("notification.empty_state.detail.description")}</p>
      </div>{/if}
  </section>
</div>
