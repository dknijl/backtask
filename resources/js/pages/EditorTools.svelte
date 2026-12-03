<script lang="ts">
  import { tick } from "svelte";
  import { DOMParser as ModelParser } from "@tiptap/pm/model";
  import { parseIssueMarkdown } from "../issues/issue-markdown";
  import { serializeRichDoc } from "../issues/rich-text";
  import { highlightCode } from "../markdown/highlight";
  import { bt } from "../backtask/text";
  import { TextSelection } from "@tiptap/pm/state";
  import type { EditorView } from "@tiptap/pm/view";
  import {
    applyBlock,
    applyLink,
    blockNames,
    formatBody,
    insertImage,
    insertPageContent,
    insertEntity,
    colorBody,
    markActive,
    markNames,
    type BlockName,
    type MarkName,
  } from "./editor";
  import EntityPicker from "./EntityPicker.svelte";
  import { safeUrl, emojiMap } from "./schema";
  import { AssetUpload } from "../assets/upload";
  import { t } from "../surface";
  import ProjectDialog from "../project/ProjectDialog.svelte";
  let {
    view,
    selection,
    assetPath,
    id,
    slug,
    project,
    uploading = $bindable(false),
  }: { view: EditorView; selection: number; assetPath: string; id: string; slug: string; project: string; uploading?: boolean } = $props();
  const glyph: Record<MarkName, string> = { bold: "B", italic: "I", underline: "U", strike: "S", code: "</>" };
  const icons = ["¶", "H1", "H2", "H3", "•", "1.", "☑", "❝", "ⓘ", "{ }", "―", "▦"];
  let popup = $state(false),
    menu = $state<HTMLDivElement>(null!),
    linkOpen = $state(false),
    url = $state(""),
    invalid = $state(false),
    error = $state(false),
    fileInput: HTMLInputElement, attachmentInput: HTMLInputElement;
  let picker = $state<"mention" | "embed" | null>(null),
    emoji = $state(false),
    emojiQuery = $state("");
  export function showMention() {
    picker = "mention";
  }
  const emojiChoices = $derived(
    Object.entries(emojiMap)
      .filter(([name]) => name.includes(emojiQuery.trim().toLowerCase()))
      .slice(0, 72)
  );
  const marks = $derived.by(() => {
    void selection;
    return Object.fromEntries(markNames.map((key) => [key, markActive(view, key)]));
  });
  const currentBlock = $derived.by((): BlockName => {
    void selection;
    const position = view.state.selection.$from;
    for (let depth = position.depth; depth > 0; depth--) {
      const node = position.node(depth);
      if (node.type.name === "heading") return ("h" + Math.min(3, node.attrs.level)) as BlockName;
      if (node.type.name !== "paragraph" && blockNames.includes(node.type.name as BlockName)) return node.type.name as BlockName;
    }
    return "paragraph";
  });
  function label(key: BlockName) {
    return /^h[123]$/u.test(key) ? t("formatting_toolbar.heading") + " " + key.slice(1) : t("formatting_toolbar." + key);
  }
  export async function showBlocks() {
    popup = true;
    await tick();
    menu?.querySelector("button")?.focus();
  }
  function closeMenu() {
    popup = false;
    view.focus();
  }
  function menuKey(event: KeyboardEvent) {
    if (event.key === "Escape") {
      event.preventDefault();
      closeMenu();
      return;
    }
    const dir = event.key === "ArrowDown" ? 1 : event.key === "ArrowUp" ? -1 : 0;
    if (!dir) return;
    const buttons = Array.from(menu.querySelectorAll("button"));
    const current = buttons.indexOf(document.activeElement as HTMLButtonElement);
    buttons[(current + dir + buttons.length) % buttons.length]?.focus();
    event.preventDefault();
  }
  function openLink() {
    url = view.state.selection.$from.marks().find((m) => m.type.name === "link")?.attrs.href ?? "";
    invalid = false;
    linkOpen = true;
  }
  function linkSubmit(event: SubmitEvent) {
    event.preventDefault();
    invalid = !safeUrl(url.trim());
    if (invalid) return;
    linkOpen = false;
    applyLink(view, url.trim());
  }
  let markdownOpen = $state(false), markdownSource = $state(""), previewMarkdown = $state(false);
  const markdownHtml = $derived(markdownOpen ? serializeRichDoc(parseIssueMarkdown(markdownSource)) : "");
  function insertMarkdown() {
    if (view.isDestroyed || !view.editable || !markdownSource.trim()) return;
    const template = document.createElement("template");
    template.innerHTML = markdownHtml;
    const doc = ModelParser.fromSchema(view.state.schema).parse(template.content);
    view.dispatch(insertPageContent(view.state, doc.content).scrollIntoView());
    markdownOpen = false;
    view.focus();
  }
  let retryFiles = $state<File[]>([]);
  let retryImages = false;

  export async function insertFiles(files: File[], event?: DragEvent, image = false) {
    if (uploading || !view.editable || !files.length) return;
    const editor = view;
    if (event) {
      const point = editor.posAtCoords({left:event.clientX, top:event.clientY});
      if (point) editor.dispatch(editor.state.tr.setSelection(TextSelection.near(editor.state.doc.resolve(point.pos))));
    }
    uploading = true;
    error = false;
    retryFiles = [];
    let index = 0;
    try {
      for (; index < files.length; index++) {
        if (editor.isDestroyed || !editor.editable) return;
        const file = files[index];
        const asset = await new AssetUpload(assetPath, {entity_type:"PAGE_DESCRIPTION",entity_identifier:id}, file).submit();
        if (editor.isDestroyed || !editor.editable) return;
        if (image) insertImage(editor, asset.id, asset.url, file.name);
        else {
          const { schema } = editor.state;
          const link = schema.marks.link.create({href:assetPath+"download/"+asset.id+"/"});
          const linkedName = schema.text(file.name, [link]);
          const cursor = editor.state.selection.$from;
          if (cursor.parent.type.spec.code) {
            const transaction = editor.state.tr;
            const afterCode = cursor.after();
            transaction.insert(afterCode, schema.nodes.paragraph.create(null, linkedName));
            transaction.setSelection(TextSelection.near(transaction.doc.resolve(afterCode + linkedName.nodeSize + 1)));
            editor.dispatch(transaction.scrollIntoView());
          } else {
            const content = index ? [schema.text(" "), linkedName] : linkedName;
            editor.dispatch(insertPageContent(editor.state, content).scrollIntoView());
          }
        }
      }
      editor.focus();
    } catch {
      error = true;
      retryFiles = files.slice(index);
      retryImages = image;
    } finally {
      uploading = false;
    }
  }

  function chooseFiles(event: Event, image: boolean) {
    const input = event.currentTarget as HTMLInputElement;
    const files = Array.from(input.files ?? []);
    input.value = "";
    void insertFiles(files, undefined, image);
  }
</script>
<div class="page-toolbox">
<div class="page-formatting" role="toolbar" aria-label={t("formatting_toolbar.label")}>
 <button class="page-block-trigger" type="button" aria-haspopup="menu" aria-expanded={popup} onmousedown={e=>e.preventDefault()} onclick={()=>popup?closeMenu():showBlocks()}>{label(currentBlock)} <small>▾</small></button>
 {#each markNames as key}
 <button type="button" aria-label={t("formatting_toolbar."+key)} title={t("formatting_toolbar."+key)} aria-pressed={marks[key]} class={'mark-'+key} onmousedown={e=>e.preventDefault()} onclick={()=>formatBody(view,key)}>{glyph[key]}</button>
 {/each}
 <button type="button" title={t("formatting_toolbar.link")} aria-label={t("formatting_toolbar.link")} onmousedown={e=>e.preventDefault()} onclick={openLink}>↗</button>
 <button type="button" disabled={uploading} title={t("formatting_toolbar.image")} aria-label={t("formatting_toolbar.image")} onmousedown={e=>e.preventDefault()} onclick={()=>fileInput.click()}>▧</button>
 <button type="button" aria-label={bt("insertMarkdown")} title={bt("insertMarkdown")} onmousedown={e=>e.preventDefault()} onclick={()=>{markdownSource="";previewMarkdown=false;markdownOpen=true}}>Markdown</button>
 <button type="button" title={t("mentions")} aria-label={t("mentions")} onmousedown={e=>e.preventDefault()} onclick={showMention}>@</button>
 <button type="button" title={t("externalEmbedComponent.input_modal.embed")} aria-label={t("externalEmbedComponent.input_modal.embed")} onmousedown={e=>e.preventDefault()} onclick={()=>picker="embed"}>▣</button>
 <button type="button" title={t("formatting_toolbar.emoji")} aria-label={t("formatting_toolbar.emoji")} onmousedown={e=>e.preventDefault()} onclick={()=>{emojiQuery="";emoji=true}}>☺</button>
 {#each ["color","backgroundColor"] as field}
 <label class="page-color-input" title={t(field==="color"?"text_color":"background_color")}><span aria-hidden="true">{field==="color"?"A":"▰"}</span><input type="color" aria-label={t(field==="color"?"text_color":"background_color")} value={field==="color"?"#316aea":"#ffedac"} onchange={e=>colorBody(view,field as "color"|"backgroundColor",e.currentTarget.value)}/></label>
 {/each}
 <button type="button" disabled={uploading} title={t("attachments")} aria-label={t("attachments")} onmousedown={e=>e.preventDefault()} onclick={()=>attachmentInput.click()}>⌕</button>
 <input hidden type="file" multiple name="document_file" bind:this={attachmentInput} onchange={e=>chooseFiles(e,false)}/>
 <input hidden type="file" accept="image/png,image/jpeg,image/gif,image/webp" name="document_image" bind:this={fileInput} onchange={e=>chooseFiles(e,true)}/>
</div>
{#if popup}
<div role="menu" tabindex="-1" class="page-block-menu" aria-label={t("formatting_toolbar.label")} bind:this={menu} onkeydown={menuKey} onfocusout={e=>{if(e.relatedTarget && !menu.contains(e.relatedTarget as Node))popup=false}}>
 {#each blockNames as key,i}
 <button type="button" role="menuitem" onmousedown={e=>e.preventDefault()} onclick={()=>{popup=false;applyBlock(view,key)}}><span>{icons[i]}</span>{label(key)}</button>
 {/each}
</div>
{/if}
{#if uploading}<span role="status">{t("saving")}</span>{/if}
{#if error}<span role="alert">{t("attachmentComponent.errors.default.title")} · {retryFiles[0]?.name}</span><button type="button" onclick={()=>insertFiles(retryFiles,undefined,retryImages)}>{t("common.retry")}</button>{/if}
</div>
{#if linkOpen}<ProjectDialog title={t("formatting_toolbar.link")} close={()=>{linkOpen=false;view.focus()}}>
 <form onsubmit={linkSubmit}><label>URL<input name="href" bind:value={url} required placeholder="https://"/></label>
 {#if invalid}<span role="alert">{t("externalEmbedComponent.error.not_valid_link")}</span>{/if}
 <button type="submit">{t("save")}</button></form></ProjectDialog>{/if}

{#if picker}<EntityPicker {slug} {project} embed={picker==="embed"} close={()=>{picker=null;view.focus()}} select={(kind,value,pid)=>{const embed=picker==="embed";picker=null;insertEntity(view,kind,value,slug,pid,embed)}}/>{/if}
{#if emoji}<ProjectDialog title={t("formatting_toolbar.emoji")} close={()=>{emoji=false;view.focus()}}>
 <input type="search" aria-label={t("search")} placeholder={t("search")} bind:value={emojiQuery}/>
 <div class="page-emoji-grid">{#each emojiChoices as [name,char]}<button type="button" aria-label={name} title={name} onclick={()=>{emoji=false;view.dispatch(view.state.tr.replaceSelectionWith(view.state.schema.nodes.emoji.create({name})));view.focus()}}>{char}</button>{/each}</div>
</ProjectDialog>{/if}

{#if markdownOpen}<ProjectDialog title={bt("insertMarkdown")} close={()=>{markdownOpen=false;view.focus()}}>
  <form onsubmit={event=>{event.preventDefault();insertMarkdown()}}>
    {#if previewMarkdown}<div class="issue-prose" use:highlightCode>{@html markdownHtml}</div>
    {:else}<label>Markdown<textarea name="page_markdown" rows="8" bind:value={markdownSource}></textarea></label>{/if}
    <button type="button" aria-pressed={previewMarkdown} onclick={()=>previewMarkdown=!previewMarkdown}>{previewMarkdown?t("edit"):t("preview")}</button>
    <button type="submit" disabled={!markdownSource.trim()}>{bt("insertMarkdown")}</button>
  </form>
</ProjectDialog>{/if}
