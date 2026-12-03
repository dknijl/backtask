<script lang="ts">
  import { onMount, type Snippet } from "svelte";
  import { apiRequest } from "../auth/client";
  import { t } from "../surface";

  let {
    select,
    upload,
    close,
  }: { select: (url: string) => void | Promise<void>; upload: Snippet; close?: () => void } = $props();
  type Photo = { id: string; urls: { small: string; regular: string }; alt_description?: string };
  let configured = $state(false);
  let tab = $state<"unsplash" | "images" | "upload">("images");
  let query = $state("");
  let photos = $state<Promise<Photo[]> | undefined>();
  let failed = $state(false),
    busy = $state(false);
  const covers = Array.from({ length: 29 }, (_, index) => "/static/cover-images/image_" + (index + 1) + ".jpg");

  function search() {
    const params = new URLSearchParams();
    if (query.trim()) params.set("query", query.trim());
    photos = apiRequest("web", "/api/unsplash/?" + params).then((result) => result.results ?? result);
  }

  onMount(() => {
    let mounted = true;
    apiRequest("web", "/api/instances/")
      .then(({ config }) => {
        if (mounted && config?.has_unsplash_configured) {
          configured = true;
          tab = "unsplash";
          search();
        }
      })
      .catch(() => {});
    return () => {
      mounted = false;
    };
  });

  async function choose(url: string) {
    if (busy) return;
    busy = true;
    failed = false;
    try {
      await select(url);
      close?.();
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
</script>

<section class="cover-gallery" aria-label={t("change_cover")}>
  <nav aria-label={t("change_cover")}>
    {#if configured}<button type="button" aria-pressed={tab === "unsplash"} onclick={() => tab = "unsplash"}>Unsplash</button>{/if}
    <button type="button" aria-pressed={tab === "images"} onclick={() => tab = "images"}>Images</button>
    <button type="button" aria-pressed={tab === "upload"} onclick={() => tab = "upload"}>Upload</button>
  </nav>
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
  {#if tab === "images"}
    <div class="covers">
      {#each covers as url, index}
        <button type="button" disabled={busy} aria-label={"Select cover image " + (index + 1)} onclick={() => choose(url)}>
          <img src={url} alt="" loading="lazy"/>
        </button>
      {/each}
    </div>
  {:else if tab === "unsplash"}
    <div class="search"><input aria-label="Search for images" placeholder="Search for images" bind:value={query} onkeydown={e=>{if (e.key === "Enter") { e.preventDefault(); search() }}}/><button type="button" onclick={search}>{t("search")}</button></div>
    {#if photos}
      {#await photos}<p role="status">{t("loading")}</p>
      {:then found}
        {#if found.length}<div class="covers">
          {#each found as photo (photo.id)}
            <button type="button" disabled={busy} aria-label={photo.alt_description || "Select image"} onclick={() => choose(photo.urls.regular)}>
              <img src={photo.urls.small} alt="" referrerpolicy="no-referrer" loading="lazy"/>
            </button>
          {/each}
        </div>{:else}<p>No images found.</p>{/if}
      {:catch}<p role="alert">{t("something_went_wrong_please_try_again")}</p><button type="button" onclick={search}>{t("common.retry")}</button>{/await}
    {/if}
  {:else}
    {@render upload()}
  {/if}
</section>

<style>
  .cover-gallery {inline-size:min(100%,36rem);padding-block:.5rem}
  .cover-gallery nav {display:flex;margin-bottom:1rem;background:var(--bg-layer-1,#f5f5f6);border-radius:.4rem;padding:3px}
  .cover-gallery nav button {flex:1;color:inherit;background:transparent;border:0;padding:.45rem .75rem;border-radius:.3rem}
  .cover-gallery nav button[aria-pressed="true"] {background:var(--bg-surface-1,#fff);box-shadow:0 1px 4px #0002}
  .covers {display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:1rem;max-height:min(45vh,32rem);overflow:auto}
  .covers button {padding:0;border:0;border-radius:4px;overflow:hidden;aspect-ratio:16/9;cursor:pointer}
  .covers img {width:100%;height:100%;object-fit:cover}
  .search {display:flex;gap:.75rem;margin-bottom:1rem}
  .search input {flex:1;min-width:0}
  @media (max-width:680px) {.covers {grid-template-columns:repeat(2,minmax(0,1fr))}}
</style>
