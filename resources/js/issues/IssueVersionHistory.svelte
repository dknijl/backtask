<script lang="ts">
  import { highlightCode } from "../markdown/highlight";
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";
  let {versionPath}:{versionPath:string}=$props();
  type Version = {id:string;last_saved_at:string};
  let versions=$state(false), selected=$state(""),retry=$state(0),cursor=$state("");
  const history = $derived.by(
    ():
      | Promise<{
          results: Version[];
          next_page_results: boolean;
          next_cursor: string;
          prev_page_results: boolean;
          prev_cursor: string;
        }>
      | undefined => {
      void retry;
      return versions
        ? apiRequest("web", versionPath + "?per_page=20" + (cursor ? "&cursor=" + encodeURIComponent(cursor) : ""))
        : undefined;
    }
  );
  const saved = $derived.by((): Promise<{ description_display_html: string }> | undefined => {
    void retry;
    return selected ? apiRequest("web", versionPath + selected + "/") : undefined;
  });
</script>
{#snippet failure()}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button type="button" onclick={()=>retry++}>{t("common.retry")}</button>{/snippet}
<details class="issue-extra" bind:open={versions}><summary>{t("page_navigation_pane.tabs.info.version_history.label")}</summary>
  {#if history}{#await history then data}
    {#each data.results as row (row.id)}<button class="issue-minor" aria-expanded={selected===row.id} onclick={()=>selected=selected===row.id?"":row.id}>{new Date(row.last_saved_at).toLocaleString(document.documentElement.lang)}</button>{:else}<p>{t("common.none")}</p>{/each}
    {#if data.prev_page_results}<button onclick={()=>{cursor=data.prev_cursor;selected="";}}>{t("prev")}</button>{/if}
    {#if data.next_page_results}<button onclick={()=>{cursor=data.next_cursor;selected="";}}>{t("next")}</button>{/if}
  {:catch}{@render failure()}{/await}{/if}
  {#if saved}{#await saved then version}<div class="issue-prose" use:highlightCode>{@html version.description_display_html}</div>{:catch}{@render failure()}{/await}{/if}
</details>
