<script lang="ts">
  import {documentDiffText} from "./markdown";
  import WikiDiff from "../backtask/WikiDiff.svelte";
  import ReadPage from "./ReadPage.svelte";
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";

  let { path, restore,slug,project,currentText="" }: { slug:string;project:string;path: string;currentText?:string; restore?: (snapshot: string) => void } = $props();
  type Version = { id: string; last_saved_at: string; description_html?: string };
  let open = $state(true),
    revision = $state(0),
    selected = $state(""),
    notice = $state("");
  const versions = $derived.by((): Promise<Version[]> | undefined => {
    void revision;
    return open ? apiRequest("web", path) : undefined;
  });
  let comparing=$state(false);
  const preview = $derived(
    open && selected
      ? apiRequest("web", path + encodeURIComponent(selected) + "/").then((row) => {
          const content = document.createElement("template");
          content.innerHTML = row.description_html ?? "";
          return { text: [...content.content.childNodes].map(n=>n.textContent??"").join("\n"),html:row.description_html ?? "",json:row.description_json,snapshot: row.canRestore ? row.description_binary : null };
        })
      : undefined
  );
</script>
<details open ontoggle={event => { open = event.currentTarget.open; if (!open) selected = ""; }}>
  <summary>{t("page_navigation_pane.tabs.info.version_history.label")}</summary>
  {#if versions}
    {#await versions}<p role="status">{t("loading")}</p>
    {:then rows}
      <ul>{#each rows as row (row.id)}
        <li><button type="button" class="secondary" data-version={row.id} aria-pressed={selected === row.id} onclick={() => selected = row.id}>
          {new Date(row.last_saved_at).toLocaleString(document.documentElement.lang)}
        </button></li>
      {/each}</ul>
    {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>
      <button onclick={() => revision++}>{t("common.retry")}</button>
    {/await}
  {/if}
  {#if preview}
    {#await preview}<p role="status">{t("loading")}</p>
    {:then version}<div data-version-preview><ReadPage {slug} {project} plain={version.text} html={version.html} content={version.json}/></div>
      <button type="button" class="quiet" aria-expanded={comparing} onclick={()=>comparing=!comparing}>{t("project_wiki.compare")}</button>
      {#if comparing}<WikiDiff before={documentDiffText(version.json,version.text)} after={currentText}/>{/if}
      {#if version.snapshot && restore}<button type="button" class="secondary" onclick={()=>{try{restore?.(version.snapshot);notice="page_navigation_pane.tabs.version_history.restore_success";revision++}catch{notice="page_navigation_pane.tabs.version_history.restore_failed"}}}>{t("restore")}</button>{/if}
      {#if notice}<p role="status">{t(notice)}</p>{/if}
    {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/await}
  {/if}
</details>
