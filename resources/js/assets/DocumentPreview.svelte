<script lang="ts">
  import { onMount } from "svelte";
  import type { PDFDocumentLoadingTask, PDFDocumentProxy, RenderTask } from "pdfjs-dist/types/src/display/api";
  import { t } from "../surface";
  import { previewUrl } from "./document-preview";

  let { name, href, downloadHref, close }: { name: string; href: string; downloadHref: string; close: () => void } = $props();
  let dialog: HTMLDialogElement;
  let surface = $state<HTMLDivElement>();
  let doc = $state.raw<PDFDocumentProxy>();
  let pageNumber = $state(1), zoom = $state(1), width = $state(0), revision = $state(0);
  let error = $state(""), retryable = $state(false), loading = $state(true), pageText = $state("");

  let nativePdf = $state(""), wordText = $state(""), diagnostic = $state("");
  let pdfBlob: Blob | undefined;

  function showNativePdf() {
    if (!pdfBlob) return fail();
    nativePdf = URL.createObjectURL(pdfBlob);
    loading = false;
    doc = undefined;
  }

  onMount(() => { dialog.showModal(); });

  function fail(status = 0) {
    loading = false;
    retryable = status !== 401 && status !== 403 && status !== 404 && status !== 415 && status !== 413 && status !== 422;
    if (status === 401 || status === 403) error = t("you_do_not_have_the_permission_to_access_this_page");
    else if (status === 404) error = t("attachment.preview.not_found");
    else if (status === 503) error = t("attachment.preview.service_unavailable");
    else if (!navigator.onLine) error = t("attachment.preview.offline");
    else error = t("attachment.preview.failed");
  }

  $effect(() => {
    void revision;
    const target = href;
    const controller = new AbortController();
    let task: PDFDocumentLoadingTask | undefined;
    const word = /\.docx$/i.test(name);
    pdfBlob = undefined; nativePdf = ""; wordText = ""; diagnostic = "";
    doc = undefined; error = ""; pageNumber = 1; loading = true; pageText = "";
    const options: RequestInit = { credentials: "same-origin", cache: "no-store", signal: controller.signal };
    async function load() {
      let url: string;
      try { url = previewUrl(target, location.origin); }
      catch { diagnostic = "URL"; return fail(); }
      let status = 0;
      let pdfResult = "PDF · FetchError";
      try {
        const response = await fetch(url, options);
        if (controller.signal.aborted) return;
        pdfResult = "PDF · HTTP " + response.status;
        if (response.ok && response.headers.get("content-type")?.split(";")[0].trim() === "application/pdf") {
          const blob = await response.blob();
          const signature = await blob.slice(0, 5).text();
          if (controller.signal.aborted) return;
          if (signature === "%PDF-") {
            pdfBlob = blob;
            const [{openPdf}, bytes] = await Promise.all([import("./pdf-document"), blob.arrayBuffer()]);
            if (controller.signal.aborted) return;
            task = openPdf(bytes);
            const result = await task.promise;
            if (!controller.signal.aborted) doc = result;
            return;
          }
        }
        status = response.ok ? 502 : response.status;
      } catch {
        if (controller.signal.aborted) return;
        if (pdfBlob) return showNativePdf();
      }

      diagnostic = pdfResult;
      if (word && (status === 0 || status >= 500 || status === 422)) {
        try {
          const text = await fetch(url, { ...options, headers: { Accept: "text/plain" } });
          if (controller.signal.aborted) return;
          diagnostic = pdfResult + " / DOCX · HTTP " + text.status;
          if (text.ok && text.headers.get("content-type")?.split(";")[0].trim() === "text/plain") {
            const body = await text.text();
            if (controller.signal.aborted) return;
            if (body) { wordText = body; loading = false; return; }
          }
          if ([401, 403, 404].includes(text.status)) status = text.status;
        } catch {
          if (controller.signal.aborted) return;
          diagnostic = pdfResult + " / DOCX · FetchError";
        }
      }
      if (!controller.signal.aborted) fail(status);
    }
    void load();
    return () => {
      controller.abort();
      void task?.destroy();
      if (nativePdf) URL.revokeObjectURL(nativePdf);
    };
  });

  $effect(() => {
    const target = surface, pdf = doc, number = pageNumber, available = width, factor = zoom;
    if (!target || !pdf || available < 1) return;
    let stale = false;
    let task: RenderTask | undefined;
    loading = true; pageText = ""; target.replaceChildren();
    async function render(target: HTMLDivElement, pdf: PDFDocumentProxy) {
      try {
        const page = await pdf.getPage(number);
        if (stale) return;
        const size = page.getViewport({scale:1});
        const cssWidth = Math.max(1, available - 16) * factor;
        const cssHeight = cssWidth * size.height / size.width;
        // Bound canvas allocation on unusual page sizes and high-density displays.
        const density = Math.min(devicePixelRatio || 1, 2, Math.sqrt(5_000_000 / (cssWidth * cssHeight)), 8192 / Math.max(cssWidth, cssHeight));
        const viewport = page.getViewport({scale:cssWidth * density / size.width});
        const canvas = document.createElement("canvas");
        canvas.width = Math.max(1, Math.floor(viewport.width));
        canvas.height = Math.max(1, Math.floor(viewport.height));
        canvas.style.width = cssWidth + "px";
        canvas.style.height = cssHeight + "px";
        canvas.setAttribute("aria-hidden", "true");
        task = page.render({canvas, viewport});
        await task.promise;
        if (stale) return;
        canvas.dataset.page = String(number);
        target.replaceChildren(canvas);
        target.scrollTop = 0; loading = false;
        const text = await page.getTextContent().catch(() => null);
        if (!stale && text) pageText = text.items.flatMap(item => "str" in item ? [item.str] : []).join(" ");
      } catch { if (!stale) showNativePdf(); }
    }
    void render(target, pdf);
    return () => { stale = true; task?.cancel(); };
  });
</script>

<dialog bind:this={dialog} class="document-preview" aria-label={name} onkeydown={event=>event.stopPropagation()} onclose={close}>
  <header>
    <h2>{name}</h2>
    <button type="button" aria-label={t("close")} onclick={()=>dialog.close()}>×</button>
  </header>
  {#if error}
    <div class="feedback"><p role="alert">{error}</p>
      {#if diagnostic}<small>{diagnostic}</small>{/if}
      {#if retryable}<button type="button" onclick={()=>revision++}>{t("common.retry")}</button>{/if}
    </div>
  {:else if nativePdf}
    <iframe title={name} src={nativePdf}></iframe>
  {:else if wordText}
    <div class="word-text">{wordText}</div>
  {:else}
    <div class="viewer">
      {#if loading}<div class="progress" role="status">{t("loading")}…</div>{/if}
      <div bind:this={surface} bind:clientWidth={width} class="paper" aria-busy={loading}></div>
      <p class="accessible-page-text">{pageText}</p>
    </div>
  {/if}
  <footer>
    {#if wordText}<button type="button" onclick={()=>revision++}>{t("common.retry")}</button>{/if}
    {#if doc && !error}
      <nav aria-label={t("common.page")}>
        <button type="button" data-step="previous" disabled={pageNumber===1} onclick={()=>pageNumber--}>{t("prev")}</button>
        <output aria-live="polite">{pageNumber} / {doc.numPages}</output>
        <button type="button" data-step="next" disabled={pageNumber===doc.numPages} onclick={()=>pageNumber++}>{t("next")}</button>
      </nav>
      <select aria-label={t("attachment.preview.zoom")} bind:value={zoom}>
        <option value={1}>100%</option><option value={1.5}>150%</option><option value={2}>200%</option>
      </select>
    {/if}
    <a href={downloadHref} download={name}>{t("page_navigation_pane.tabs.assets.download_button")}</a>
  </footer>
</dialog>

<style>
  .document-preview{box-sizing:border-box;margin:auto;width:min(68rem,96vw);height:min(54rem,94dvh);max-width:100vw;max-height:100dvh;padding:0;overflow:hidden;border:1px solid var(--border-subtle);border-radius:.7rem;color:var(--txt-primary);background:var(--bg-surface-1)}
  .document-preview[open]{display:flex;flex-direction:column}
  .document-preview::backdrop{background:rgb(0 0 0 / .5)}
  .document-preview header,.document-preview footer{display:flex;align-items:center;gap:.6rem;padding:.65rem .9rem;flex:none;flex-wrap:wrap}
  .document-preview header{justify-content:space-between;border-bottom:1px solid var(--border-subtle)}
  h2{font-weight:600;font-size:1rem;line-height:1.35;margin:0;overflow-wrap:anywhere;flex:1;min-width:0}
  footer{border-top:1px solid var(--border-subtle)}
  nav{display:flex;align-items:center;gap:.45rem}
  a{margin-inline-start:auto;color:var(--txt-accent-primary)}
  button,select{cursor:pointer;padding:.35rem .65rem;border-radius:.35rem;border:1px solid var(--border-subtle);background:var(--bg-surface-1);color:inherit;font:inherit}
  button:disabled{cursor:default;opacity:.5}
  header button{font-size:1.2rem;line-height:1.2}
  iframe,.word-text{flex:1;min-height:0;border:0}
  .word-text{overflow:auto;padding:1.5rem;white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.65}
  .viewer,.feedback{position:relative;flex:1;min-height:0;min-width:0}
  .feedback{display:grid;align-content:center;justify-items:center;gap:1rem;text-align:center;padding:1rem}
  .paper{position:absolute;inset:0;overflow:auto;overscroll-behavior:contain;scrollbar-gutter:stable;background:var(--bg-layer-2)}
  .paper :global(canvas){display:block;max-width:none;margin:.5rem auto;background:white;box-shadow:0 1px 5px #0004}
  .progress{position:absolute;inset:0;display:grid;place-content:center;pointer-events:none;z-index:1}
  .accessible-page-text{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)}
  @media(max-width:600px){.document-preview{width:100vw;height:100dvh;border-radius:0}.document-preview footer{padding:.5rem;gap:.4rem}}
</style>
