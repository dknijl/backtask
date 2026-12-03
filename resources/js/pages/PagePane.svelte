<script lang="ts">
  import { isPreviewDocument } from "../assets/document-preview";
  import DocumentPreviewButton from "../assets/DocumentPreviewButton.svelte";
  import { t } from "../surface";
  import Versions from "./Versions.svelte";
  import { onMount } from "svelte";
  let {
    tab,
    change,
    path,
    restore,
    paper, currentText,
    slug,
    project,
  }: {
    tab: string;
    change: (tab: string) => void;
    path: string;
    restore?: (snapshot: string) => void;
    currentText:()=>string;paper: HTMLElement; slug:string;project:string;
  } = $props();
  let revision = $state(0);
  onMount(() => {
    const observer = new MutationObserver(() => revision++);
    observer.observe(paper, {
      childList: true,
      characterData: true,
      subtree: true,
      attributes: true,
      attributeFilter: ["src","href"],
    });
    return () => observer.disconnect();
  });
  const content = $derived.by(() => {
    void revision;
    return paper?.querySelector(".document-body");
  });
  const headings = $derived.by(() => {
    void revision;
    return [...(content?.querySelectorAll<HTMLElement>("h1,h2,h3,h4,h5,h6") ?? [])];
  });
  const textForDiff=$derived.by(()=>{void revision;return tab==="version_history"?currentText():""});
  const images = $derived.by(() => {
    void revision;
    return [...(content?.querySelectorAll<HTMLImageElement>("img[src]") ?? [])];
  });
  const attachments=$derived.by(()=>{void revision;const prefix="/api/assets/v2/workspaces/"+encodeURIComponent(slug)+"/projects/"+project+"/download/";return [...(content?.querySelectorAll<HTMLAnchorElement>("a[href]")??[])].filter(a=>a.origin===location.origin && a.pathname.startsWith(prefix))});
  const info = $derived.by(() => {
    void revision;
    const text = content?.textContent ?? "",
      words = [...new Intl.Segmenter(document.documentElement.lang, { granularity: "word" }).segment(text)].filter(
        (w) => w.isWordLike
      ).length;
    return { words, characters: [...text].length, paragraphs: content?.querySelectorAll("p").length ?? 0 };
  });
</script>
<aside class="page-history">
 <header><b>{t(tab==="version_history"?"page_navigation_pane.tabs.info.version_history.label":"pages")}</b>
 <button aria-label={t("page_navigation_pane.close_button")} onclick={()=>change("")}>×</button></header>
 {#if tab==="version_history"}<Versions currentText={textForDiff} {path} {restore} {slug} {project}/>
 {:else}
 <nav aria-label={t("pages")}>{#each ["outline","info","assets"] as key}<button aria-current={tab===key?"page":undefined} onclick={()=>change(key)}>{t("page_navigation_pane.tabs."+key+".label")}</button>{/each}</nav>
 {#if tab==="outline"}
 {#each headings as heading}<button class="page-outline-row" style:padding-inline-start={(Number(heading.tagName.slice(1))-1)*9+4+"px"} onclick={()=>heading.scrollIntoView({block:"center"})}>{heading.textContent}</button>{:else}<p>{t("page_navigation_pane.tabs.outline.empty_state.title")}</p>{/each}
 {:else if tab==="assets"}
 {#each images as image}<a class="page-asset-row" href={image.src} target="_blank" rel="noopener noreferrer"><img src={image.src} alt=""/>{image.alt||t("formatting_toolbar.image")}</a>{/each}
 {#each attachments as link (link)}
   {@const name = link.textContent?.trim() || ""}
   <div class="page-file"><a class="page-asset-row" href={link.href} download>{name}</a>
     {#if isPreviewDocument(name)}<DocumentPreviewButton {name} href={link.href}/>{/if}
   </div>
 {/each}
 {#if !images.length && !attachments.length}<p>{t("page_navigation_pane.tabs.assets.empty_state.title")}</p>{/if}
 {:else}
 <dl>{#each Object.entries(info) as [key,value]}<div><dt>{t("page_navigation_pane.tabs.info.document_info."+key)}</dt><dd>{value}</dd></div>{/each}</dl>
 <button class="page-outline-row" onclick={()=>change("version_history")}>{t("page_navigation_pane.tabs.info.version_history.label")}</button>
 {/if}{/if}
</aside>
