<script lang="ts">
  import { onMount, tick } from "svelte";
  import type { EditorView } from "@tiptap/pm/view";
  import type { Node } from "@tiptap/pm/model";
  import { t } from "../surface";
  import { active, applyFormat, blockNames, insertImage, insertMention, linkUrl, markNames, openEditor, serializeRichDoc, setLink } from "./rich-text";
  import { fileDrop } from "../assets/file-drop";
  import { highlightCode } from "../markdown/highlight";
  import { markdownDestination, markdownText } from "../markdown/escape";
  import { issueMarkdownSource, parseIssueMarkdown } from "./issue-markdown";
  import "../../css/issue-editor.css";
  import { bt } from "../backtask/text";

  let {
    initial = "",
    name,
    label,
    changed,
    upload, mentions=[], busy = $bindable(false),
  }: {
    busy?: boolean;
    initial?: string;
    name: string;
    label: string;
    changed: (html: string, hasContent: boolean) => void;
    mentions?: {label:string;href:string}[];
    upload?: (file: File) => Promise<{ url: string }>;
  } = $props();
  let choosingMention=$state(false), mentionQuery=$state("");
  let host: HTMLDivElement;
  let urlInput = $state<HTMLInputElement>(null!),
    fileInput = $state<HTMLInputElement>(null!);
  let editor = $state.raw<EditorView>(),
    selection = $state(0);
  type Mode = "rich" | "markdown" | "preview";
  let mode = $state<Mode>("rich"), source = $state(""), preview = $state(""), keepRich = $state(false);
  let sourceDoc: Node | undefined;
  let sourceInput = $state<HTMLTextAreaElement>();
  const japanese = document.documentElement.lang.startsWith("ja");
  const richLabel = japanese ? "リッチテキスト" : "Rich text";
  async function selectMode(next: Mode) {
    if (!editor || busy || next === mode) return;
    const doc = editor.state.doc;
    keepRich = false;
    if (next === "markdown" && sourceDoc !== doc) {
      const converted = issueMarkdownSource(doc);
      if (converted === null) { keepRich = true; return; }
      source = converted;
      sourceDoc = doc;
    }
    if (next === "preview") preview = serializeRichDoc(doc);
    mode = next;
    await tick();
    if (next === "markdown") sourceInput?.focus();
    if (next === "rich") editor.focus();
  }
  function writeMarkdown(value: string) {
    if (!editor) return;
    source = value;
    const doc = parseIssueMarkdown(value);
    if (!doc.eq(editor.state.doc))
      editor.dispatch(editor.state.tr.replaceWith(0, editor.state.doc.content.size, doc.content));
    sourceDoc = editor.state.doc;
  }
  let choosingLink = $state(false),
    href = $state(""),
    failed = $state(false);
  const marks = $derived.by(() => {
    void selection;
    return Object.fromEntries([...markNames, ...blockNames, "link"].map((key) => [key, !!editor && active(editor, key)]));
  });
  const formatting = (name: string) => t("formatting_toolbar." + name);
  const glyph = { bold: "B", italic: "I", underline: "U", strike: "S", code: "‹›" };
  onMount(() => {
    const view = openEditor(host, initial, name, label, changed, () => {
      selection++;
    });
    editor = view;
    return () => view.destroy();
  });
  async function showLink() {
    if (!editor) return;
    const cursor = editor.state.selection.$from;
    href = cursor.marks().find((mark) => mark.type.name === "link")?.attrs.href ?? "";
    choosingLink = true;
    await tick();
    urlInput.focus();
  }
  function applyLink() {
    if (editor && setLink(editor, href)) choosingLink = false;
  }
  async function uploadImages(files: File[]) {
    const view = editor;
    if (!upload || !view || busy || mode === "preview") return;
    busy = true;
    failed = false;
    try {
      for (const file of files) {
        const image = await upload(file);
        if (view.isDestroyed) return;
        if (mode === "markdown" && sourceInput) {
          const alt = markdownText(file.name.replace(/[\r\n]/gu, " "));
          const syntax = "![" + alt + "](" + markdownDestination(image.url) + ")";
          sourceInput.setRangeText(syntax, sourceInput.selectionStart, sourceInput.selectionEnd, "end");
          writeMarkdown(sourceInput.value);
          sourceInput.focus();
        } else insertImage(view, image.url, file.name);
      }
    } catch {
      failed = true;
    } finally {
      busy = false;
    }
  }
  function chooseImages(event:Event) {
    const input = event.currentTarget as HTMLInputElement;
    const files = Array.from(input.files ?? []);
    input.value = "";
    void uploadImages(files);
  }
</script>

<div class="issue-rich-editor" aria-busy={busy} use:fileDrop={upload ? {enabled:!busy && mode!=="preview", select:uploadImages} : undefined}>
  <div class="issue-editor-modes" role="group" aria-label={label}>
    <button type="button" disabled={busy} aria-pressed={mode==="rich"} onclick={()=>selectMode("rich")}>{richLabel}</button>
    <button type="button" disabled={busy} aria-pressed={mode==="markdown"} onclick={()=>selectMode("markdown")}>Markdown</button>
    <button type="button" disabled={busy} aria-pressed={mode==="preview"} onclick={()=>selectMode("preview")}>{t("preview")}</button>
  </div>
  {#if keepRich}<p class="issue-editor-hint" role="status">{japanese ? "この本文にはMarkdownで表せない書式があります。リッチテキストで編集できます。" : "This content uses formatting that Markdown cannot represent. Edit it in rich text."}</p>{/if}
  {#if upload}<input hidden type="file" multiple bind:this={fileInput} accept="image/*" aria-label={formatting("image")} onchange={chooseImages}/>{/if}
  {#if mode==="markdown"}
    {#if upload}<button type="button" class="secondary" disabled={busy} onclick={()=>fileInput.click()}>{formatting("image")}</button>{/if}
    <textarea class="issue-markdown-input" name={name+"_markdown"} aria-label={label+" · Markdown"} bind:this={sourceInput}
      value={source} oninput={event=>writeMarkdown(event.currentTarget.value)}></textarea>
  {:else if mode==="preview"}
    <div class="issue-prose tiptap issue-markdown-preview" aria-label={label+" · "+t("preview")} use:highlightCode>{@html preview}</div>
  {/if}
  <div hidden={mode!=="rich"}>
  <div class="issue-rich-tools" role="group" aria-label={formatting("label")}>
    <select aria-label={formatting("label")}
      value={blockNames.findLast(key => marks[key]) ?? "paragraph"}
      onchange={event => editor && applyFormat(editor,event.currentTarget.value as (typeof blockNames)[number])}>
      {#each blockNames as block}
        <option value={block}>{formatting(block)}</option>
      {/each}
    </select>
    {#each markNames as mark}
      <button type="button" class={"issue-format-"+mark} aria-label={formatting(mark)} title={formatting(mark)}
        aria-pressed={marks[mark]} onmousedown={event=>event.preventDefault()} onclick={()=>editor && applyFormat(editor,mark)}>{glyph[mark]}</button>
    {/each}
    <button type="button" aria-label={formatting("link")} title={formatting("link")} aria-expanded={choosingLink}
      onmousedown={event=>event.preventDefault()} onclick={showLink}>
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="m10 13 4-4m-5 7-2 2a4 4 0 0 1-6-6l4-4a4 4 0 0 1 6 0m2 0 2-2a4 4 0 0 1 6 6l-4 4a4 4 0 0 1-6 0"/></svg>
    </button>
    {#if mentions.length}<button type="button" aria-label={bt("mention")} title={bt("mention")} aria-expanded={choosingMention} onmousedown={e=>e.preventDefault()} onclick={()=>{choosingMention=!choosingMention;mentionQuery=""}}>@</button>{/if}
    {#if upload}
      <button type="button" aria-label={formatting("image")} title={formatting("image")} disabled={busy} onclick={()=>fileInput.click()}>
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="8" cy="8" r="1.5"/><path d="m3 18 6-6 4 4 3-3 5 5"/></svg>
      </button>
    {/if}
  </div>
  {#if choosingMention}<div class="issue-mention-picker">
    <input type="search" aria-label={bt("mention")} bind:value={mentionQuery}/>
    {#each mentions.filter(m=>m.label.toLocaleLowerCase().includes(mentionQuery.toLocaleLowerCase())) as member (member.href)}
      <button type="button" onclick={()=>{if(editor)insertMention(editor,member.label,member.href);choosingMention=false;}}>@{member.label}</button>
    {/each}
  </div>{/if}
  {#if choosingLink}
    <div class="issue-rich-link">
      <input type="text" inputmode="url" aria-label="URL" placeholder="https://" bind:this={urlInput} bind:value={href}
        onkeydown={event=>{if(event.key==="Enter"){event.preventDefault();applyLink();}if(event.key==="Escape"){event.preventDefault();event.stopPropagation();choosingLink=false;editor?.focus();}}}/>
      <button type="button" disabled={!linkUrl(href)} onclick={applyLink}>{t("save")}</button>
      <button type="button" onclick={()=>{choosingLink=false;editor?.focus();}}>{t("cancel")}</button>
    </div>
  {/if}
  <div bind:this={host}></div>
  </div>
  {#if busy}<p role="status">{t("saving")}</p>{/if}
  {#if failed}<p role="alert">{t("something_went_wrong_please_try_again")}</p>{/if}
</div>
