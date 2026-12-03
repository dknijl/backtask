<script lang="ts">
  import DraftFields, { type DraftProperties } from "./DraftFields.svelte";
  import Icon from "../navigation/Icon.svelte";
  import { onMount, tick } from "svelte";
  import { t } from "../surface";
  import {
    get,
    write,
    workspaceApi,
    paragraph,
    type Page,
    type Project,
  } from "./client";
  import draftArt from "./art/draft.svg?url";
  import stickyArt from "./art/stickies.svg?url";

  let {
    slug,
    kind,
    role,
  }: { slug: string; kind: "drafts" | "stickies"; role: number } = $props();
  interface Note extends DraftProperties {
    id: string;
    name: string | null;
    description_stripped: string | null;
    project_id?: string;
    priority?: string;
    background_color?: string;
  }
  let notes = $state<Note[]>([]),
    projects = $state<Project[]>([]),
    error = $state(""),
    query = $state(""),
    next = $state("");
  let busy = $state(false),
    loading = $state(true),
    editing = $state<Note | null>(null),
    name = $state(""),
    body = $state(""),
    project = $state(""),
    priority = $state("none"),
    color = $state("gray");
  let revision = $state(0);
  let properties = $state<Partial<DraftProperties>>({});
  let dialog = $state<HTMLDialogElement>(null!),
    confirm: HTMLDialogElement,
    titleInput: HTMLInputElement;
  const draft = $derived(kind === "drafts"),
    base = $derived(workspaceApi(slug)),
    url = $derived(base + (draft ? "draft-issues/" : "stickies/"));
  const title = $derived(t(draft ? "sidebar.drafts" : "sidebar.stickies"));
  const canCreate = $derived(!draft || role >= 15);
  async function load(cursor = "") {
    const search = new URLSearchParams({ per_page: "40" });
    if (query.trim() && !draft) search.set("query", query.trim());
    if (cursor) search.set("cursor", cursor);
    const data = await get<Page<Note>>(url + "?" + search);
    notes = cursor ? [...notes, ...data.results] : data.results;
    next = data.next_page_results ? data.next_cursor : "";
  }
  const fail = (e: unknown) => {
    error = e instanceof Error ? e.message : t("error");
  };
  onMount(async () => {
    try {
      await load();
      if (draft)
        projects = (await get<Project[]>(base + "projects/")).filter(
          (p) => p.member_role && p.member_role >= 15 && !p.archived_at,
        );
    } catch (e) {
      fail(e);
    } finally {
      loading = false;
    }
  });
  async function open(note: Note | null) {
    editing = note;
    revision++;
    properties = {};
    name = note?.name ?? "";
    body = note?.description_stripped ?? "";
    project = note?.project_id ?? "";
    priority = note?.priority ?? "none";
    color = note?.background_color ?? "gray";
    error = "";
    dialog.showModal();
    await tick();
    titleInput.focus();
  }
  async function save(publish = false) {
    if (busy) return;
    busy = true;
    error = "";
    try {
      const data: Record<string, unknown> = { name };
      if (!editing || body !== (editing.description_stripped ?? ""))
        data.description_html = paragraph(body);
      if (draft) {
        data.project_id = project || null;
        data.priority = priority;
        Object.assign(data, properties);
      } else data.background_color = color;
      const saved = await write<Note>(
        url + (editing ? editing.id + "/" : ""),
        editing ? "PATCH" : "POST",
        data,
      );
      if (publish) {
        editing = saved;
        await write(base + "draft-to-issue/" + saved.id + "/", "POST", {
          name,
        });
      }
      dialog.close();
      await load();
    } catch (e) {
      fail(e);
    } finally {
      busy = false;
    }
  }
  async function remove() {
    if (!editing || busy) return;
    busy = true;
    try {
      await write(url + editing.id + "/", "DELETE");
      confirm.close();
      dialog.close();
      await load();
    } catch (e) {
      fail(e);
    } finally {
      busy = false;
    }
  }
</script>

<header class="personal-bar">
  <h1><Icon name={draft ? "Drafts" : "MultipleSticky"} />{title}</h1>
  {#if canCreate}<button class="primary" onclick={() => open(null)}
      >{t(
        draft
          ? "workspace_draft_issues.draft_an_issue"
          : "stickies.empty_state.general.primary_button.text",
      )}</button
    >{/if}
</header>
{#if error && !dialog?.open}<p role="alert">{error}</p>{/if}
{#if !draft && (notes.length || query)}<form
    class="note-search"
    onsubmit={(e) => {
      e.preventDefault();
      load().catch(fail);
    }}
  >
    <input type="search" aria-label={t("search")} bind:value={query} /><button
      >{t("search")}</button
    >
  </form>{/if}
{#if loading}<p aria-busy="true">{t("loading")}</p>
{:else if !notes.length}<div class="personal-empty">
    <div>
      <img src={draft ? draftArt : stickyArt} alt="" />
      <h2>
        {t(
          draft
            ? "workspace_empty_state.drafts.title"
            : query
              ? "stickies.empty_state.search.title"
              : "stickies.empty_state.general.title",
        )}
      </h2>
      <p>
        {t(
          draft
            ? "workspace_empty_state.drafts.description"
            : query
              ? "stickies.empty_state.search.description"
              : "stickies.empty_state.general.description",
        )}
      </p>
      {#if canCreate && !query}<button
          class="primary"
          onclick={() => open(null)}
          >{t(
            draft
              ? "workspace_empty_state.drafts.cta_primary"
              : "stickies.empty_state.general.primary_button.text",
          )}</button
        >{/if}
    </div>
  </div>
{:else}<div class:note-board={!draft} class:draft-list={draft}>
    {#each notes as note (note.id)}<button
        class="note"
        class:sticky={!draft}
        data-color={note.background_color}
        onclick={() => open(note)}
        ><strong>{note.name || note.description_stripped || title}</strong
        >{#if note.description_stripped && note.name}<span
            >{note.description_stripped}</span
          >{/if}{#if draft && note.project_id}<small
            >{projects.find((p) => p.id === note.project_id)?.name}</small
          >{/if}</button
      >{/each}
  </div>
  {#if next}<button onclick={() => load(next).catch(fail)}
      >{t("common.load_more")}</button
    >{/if}{/if}
<dialog bind:this={dialog} class="personal-dialog">
  <form
    onsubmit={(e) => {
      e.preventDefault();
      save();
    }}
  >
    <div class="dialog-heading">
      <h2>{title}</h2>
      <button
        type="button"
        aria-label={t("close")}
        onclick={() => dialog.close()}>×</button
      >
    </div>
    <label
      >{t("title")}<input
        bind:this={titleInput}
        bind:value={name}
        maxlength="255"
        required={draft}
      /></label
    >
    <label
      >{t("description")}<textarea rows="6" bind:value={body}></textarea></label
    >
    {#if draft}<label
        >{t("common.project")}<select
          bind:value={project}
          onchange={() => {
            properties = {};
          }}
          disabled={Boolean(editing?.project_id)}
          ><option value="">—</option>{#each projects as p}<option value={p.id}
              >{p.name}</option
            >{/each}</select
        ></label
      >
      <label
        >{t("priority")}<select bind:value={priority}
          >{#each ["none", "urgent", "high", "medium", "low"] as p}<option
              value={p}>{t(p)}</option
            >{/each}</select
        ></label
      >
      {#if project && projects.some((p) => p.id === project)}{#key [project, revision].join("/")}<DraftFields
            {base}
            project={projects.find((p) => p.id === project)!}
            initial={editing ?? {}}
            changed={(fields) => {
              properties = { ...properties, ...fields };
            }}
          />{/key}{/if}
    {:else}<label
        >{t("background_color")}<select bind:value={color}
          >{#each ["gray", "peach", "pink", "orange", "green", "light-blue", "dark-blue", "purple"] as c}<option
              value={c}>{c}</option
            >{/each}</select
        ></label
      >{/if}
    {#if error}<p role="alert">{error}</p>{/if}
    <footer>
      {#if editing}<button type="button" onclick={() => confirm.showModal()}
          >{t("delete")}</button
        >{/if}<button type="button" onclick={() => dialog.close()}
        >{t("cancel")}</button
      >{#if draft && project}<button
          type="button"
          disabled={busy || !name.trim()}
          onclick={() => save(true)}>{t("sidebar.new_work_item")}</button
        >{/if}<button class="primary" disabled={busy}>{t("save")}</button>
    </footer>
  </form>
</dialog>
<dialog bind:this={confirm} class="personal-dialog">
  <h2>{t("delete")} · {editing?.name || title}</h2>
  <footer>
    <button onclick={() => confirm.close()}>{t("cancel")}</button><button
      class="danger"
      disabled={busy}
      onclick={remove}>{t("delete")}</button
    >
  </footer>
</dialog>
