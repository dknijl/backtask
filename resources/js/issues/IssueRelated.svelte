<script lang="ts">
  import {getContext} from "svelte";
  const display=getContext<()=>{parent_issues:boolean}|undefined>("backtask-project-display");
  import IssueVersionHistory from "./IssueVersionHistory.svelte";
  import RelatedIssuePicker from "./RelatedIssuePicker.svelte";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  import Icon from "../navigation/Icon.svelte";
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  let {
    path,
    slug,
    project,
    issue,
    parentId,
    mayManage,
  }: {
    path: string;
    slug: string;
    project: string;
    issue: string;
    parentId?: string | null;
    mayManage: boolean;
  } = $props();
  type Item = { id: string; name: string; project_id: string };
  type Link = { id: string; url: string; title: string | null; metadata?: { title?: string; favicon?: string } };
  const linkTitle = (row: Link) => row.title || row.url;
  const favicon = (row: Link) => {
    const value = row.metadata?.favicon;
    return typeof value === "string" && value.length <= 140000 && /^data:image\/(png|webp|jpeg|gif|avif|x-icon|vnd\.microsoft\.icon);base64,[a-z0-9+/]+=*$/i.test(value) ? value : undefined;
  };
  let copied = $state("");
  async function copyLink(row: Link) {
    try { await navigator.clipboard.writeText(row.url); copied = row.id; }
    catch { failed = true; }
  }
  type Picker = "parent" | "sub_issue" | "issue_relation";
  let children = $state(false),
    relations = $state(false),
    links = $state(false),
    parentOpen = $state(false);
  let retry = $state(0),
    busy = $state(false),
    failed = $state(false),
    picker = $state<Picker | null>(null);
  let parent = $derived(parentId ?? null);
  let editor = $state<"link" | "child" | null>(null),
    linkId = $state(""),
    title = $state(""),
    url = $state("");
  const base = $derived(
    "/api/workspaces/" +
      encodeURIComponent(slug) +
      "/projects/" +
      project +
      "/",
  );
  const versionPath = $derived(
    base + "work-items/" + issue + "/description-versions/",
  );
  const pickerLabel: Record<Picker, string> = {
    parent: "issue.add.parent",
    sub_issue: "issue.add.existing",
    issue_relation: "issue.add.relation",
  };
  const childList = $derived.by(
    (): Promise<{ sub_issues: Item[] }> | undefined => {
      void retry;
      return children ? apiRequest("web", path + "sub-issues/") : undefined;
    },
  );
  const related = $derived.by(
    (): Promise<Record<string, Item[]>> | undefined => {
      void retry;
      return relations
        ? apiRequest("web", path + "issue-relation/")
        : undefined;
    },
  );
  const external = $derived.by((): Promise<Link[]> | undefined => {
    void retry;
    return links ? apiRequest("web", path + "issue-links/") : undefined;
  });
  const parentItem = $derived.by((): Promise<Item> | undefined => {
    void retry;
    return parent && parentOpen
      ? apiRequest("web", base + "issues/" + parent + "/")
      : undefined;
  });
  const href = (row: Item) =>
    "/" +
    encodeURIComponent(slug) +
    "/projects/" +
    row.project_id +
    "/issues/" +
    row.id +
    "/";
  const safe = (url: string) => {
    try {
      return ["http:", "https:"].includes(new URL(url).protocol);
    } catch {
      return false;
    }
  };
  function showLink(link?: Link) {
    failed = false;
    editor = "link";
    linkId = link?.id ?? "";
    title = link?.title ?? "";
    url = link?.url ?? "";
  }
  async function choose(id: string, kind: string) {
    if (picker === "parent") {
      await apiRequest("web", path, "PATCH", { parent: id });
      parent = id;
    } else if (picker === "sub_issue")
      await apiRequest("web", path + "sub-issues/", "POST", {
        sub_issue_ids: [id],
      });
    else
      await apiRequest("web", path + "issue-relation/", "POST", {
        relation_type: kind,
        issues: [id],
      });
    retry++;
  }
  async function mutate(
    target: string,
    method: string,
    data?: Record<string, unknown>,
    done?: () => void,
  ) {
    busy = true;
    failed = false;
    try {
      await apiRequest("web", target, method, data);
      done?.();
      retry++;
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
  function save(e: SubmitEvent) {
    e.preventDefault();
    if (editor === "child")
      return mutate(
        base + "issues/",
        "POST",
        { name: title.trim(), parent_id: issue },
        () => (editor = null),
      );
    return mutate(
      path + "issue-links/" + (linkId ? linkId + "/" : ""),
      linkId ? "PATCH" : "POST",
      { title: title.trim(), url: url.trim() },
      () => (editor = null),
    );
  }
</script>

{#snippet failure()}<button class="issue-minor" onclick={() => retry++}
    >{t("common.retry")}</button
  >{/snippet}
<details class="issue-extra issue-related" bind:open={parentOpen}>
  <summary>{t("common.parent")}</summary>
  {#if parentItem}{#await parentItem then row}<a data-plane-nav href={href(row)}
        >{row.name}</a
      >{:catch}{@render failure()}{/await}
  {:else if !parent}<p>{t("common.none")}</p>{/if}
  {#if mayManage}{#if display?.()?.parent_issues!==false}<button class="issue-minor" onclick={() => (picker = "parent")}
      >{t(parent ? "change_parent_issue" : "issue.add.parent")}</button
    >
    {/if}{#if parent}<button
        class="issue-minor"
        disabled={busy}
        onclick={() =>
          mutate(path, "PATCH", { parent: null }, () => (parent = null))}
        >{t("remove_parent_issue")}</button
      >{/if}
  {/if}
</details>
<details class="issue-extra issue-related" bind:open={children}>
  <summary>{t("common.sub_work_items")}</summary>
  {#if childList}{#await childList then result}{#each result.sub_issues as row (row.id)}<div
          class="related-item"
        >
          <a data-plane-nav href={href(row)}>{row.name}</a
          >{#if mayManage}<button
              class="issue-minor"
              aria-label={t("remove") + " · " + row.name}
              disabled={busy}
              onclick={() =>
                mutate(base + "issues/" + row.id + "/", "PATCH", {
                  parent: null,
                })}><Icon name="Close" size={13} /></button
            >{/if}
        </div>{:else}<p>
          {t("common.none")}
        </p>{/each}{:catch}{@render failure()}{/await}{/if}
  {#if mayManage && display?.()?.parent_issues!==false}<button
      class="issue-minor"
      onclick={() => (picker = "sub_issue")}>{t("issue.add.existing")}</button
    >
    <button
      class="issue-minor"
      onclick={() => {
        title = "";
        failed = false;
        editor = "child";
      }}>{t("issue.add.sub_issue")}</button
    >{/if}
</details>
<details class="issue-extra issue-related" bind:open={relations}>
  <summary>{t("common.relations")}</summary>
  {#if related}{#await related then groups}{#each Object.entries(groups).flatMap( ([kind, rows]) => rows.map( (row) => ({ kind, row }) ) ) as { kind, row } (kind + row.id)}
        <div class="related-item">
          <a data-plane-nav href={href(row)}
            >{row.name} <small>{t("issue.relation." + kind)}</small></a
          >
          {#if mayManage}<button
              class="issue-minor"
              disabled={busy}
              aria-label={t("common.actions.remove_relation") +
                " · " +
                row.name}
              onclick={() =>
                mutate(path + "remove-relation/", "POST", {
                  related_issue: row.id,
                })}><Icon name="Close" size={13} /></button
            >{/if}
        </div>{:else}<p>
          {t("common.none")}
        </p>{/each}{:catch}{@render failure()}{/await}{/if}
  {#if mayManage}<button
      class="issue-minor"
      onclick={() => (picker = "issue_relation")}
      >{t("issue.add.relation")}</button
    >{/if}
</details>
<details class="issue-extra issue-related" bind:open={links}>
  <summary>{t("common.links")}</summary>
  {#if external}{#await external then rows}{#each rows as row (row.id)}<div
          class="related-item"
        >
          {#if favicon(row)}<img width="16" height="16" alt="" src={favicon(row)} />{:else}<Icon name="Link" />{/if}
          {#if safe(row.url)}<a
              href={row.url}
              target="_blank"
              rel="noopener noreferrer" title={row.url}>{linkTitle(row)}{#if typeof row.metadata?.title === "string" && row.metadata.title}<small> {row.metadata.title}</small>{/if}</a
            >{:else}<span>{linkTitle(row)}</span>{/if}
          <button type="button" class="issue-minor" aria-label={t("copy_link") + " · " + linkTitle(row)} title={t("copy_link")} onclick={() => copyLink(row)}><Icon name="Link" size={14} /></button>
          {#if copied === row.id}<small role="status">{t("link_copied")}</small>{/if}
          {#if mayManage}<button
              class="issue-minor"
              aria-label={t("edit") + " · " + linkTitle(row)}
              onclick={() => showLink(row)}>{t("edit")}</button
            >
            <button
              class="issue-minor"
              disabled={busy}
              aria-label={t("remove") + " · " + linkTitle(row)}
              onclick={() =>
                mutate(path + "issue-links/" + row.id + "/", "DELETE")}
              ><Icon name="Close" size={13} /></button
            >{/if}
        </div>{:else}<p>
          {t("common.no_links_added_yet")}
        </p>{/each}{:catch}{@render failure()}{/await}{/if}
  {#if mayManage}<button class="issue-minor" onclick={() => showLink()}
      >{t("issue.add.link")}</button
    >{/if}
</details>
{#if failed && !editor}<p role="alert">
    {t("something_went_wrong_please_try_again")}
  </p>{/if}
{#if picker}<RelatedIssuePicker
    {base}
    {issue}
    kind={picker}
    title={t(pickerLabel[picker])}
    select={choose}
    close={() => (picker = null)}
  />{/if}
{#if editor}
  <ProjectDialog
    title={t(
      editor === "child"
        ? "issue.add.sub_issue"
        : linkId
          ? "edit"
          : "issue.add.link",
    )}
    close={() => {
      editor = null;
      failed = false;
    }}
  >
    <form class="related-form" onsubmit={save}>
      {#if editor === "link"}<label
          >{t("links.modal.url.text")}<input
            name="url"
            required
            bind:value={url}
          /></label
        >{/if}
      <label
        >{t(editor === "child" ? "title" : "links.modal.title.text")}<input
          name="title"
          required={editor === "child"}
          maxlength="255"
          bind:value={title}
        /></label
      >
      {#if failed}<p role="alert">
          {t("something_went_wrong_please_try_again")}
        </p>{/if}
      <button class="project-primary" disabled={busy}
        >{t("save_changes")}</button
      >
    </form>
  </ProjectDialog>
{/if}
<IssueVersionHistory {versionPath} />

<style>
  .related-item {
    display: flex;
    align-items: center;
    gap: 0.35rem;
    margin: 0.35rem 0;
  }
  .related-item small { color: var(--plane-text-secondary, currentColor); }
  .related-item img { object-fit: contain; }
  .related-item a,
  .related-item > span {
    flex: 1;
    min-width: 0;
    overflow-wrap: anywhere;
  }
  .issue-related .issue-minor {
    margin: 0.15rem 0;
    padding: 3px 6px;
  }
  .related-form {
    padding: 0.75rem 1rem;
    display: grid;
    gap: 0.75rem;
  }
  .related-form label {
    display: grid;
    gap: 0.3rem;
  }
  .related-form button {
    justify-self: end;
  }
</style>
