/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import { editorHighlight } from "../markdown/editor-highlight.ts";
import { baseKeymap, chainCommands, lift, setBlockType, toggleMark, wrapIn } from "@tiptap/pm/commands";
import { history, redo, undo } from "@tiptap/pm/history";
import { keymap } from "@tiptap/pm/keymap";
import { DOMParser as ModelParser, DOMSerializer, Schema, type MarkSpec, type NodeSpec } from "@tiptap/pm/model";
import { liftListItem, sinkListItem, splitListItem, wrapInList } from "@tiptap/pm/schema-list";
import { EditorState, type Command } from "@tiptap/pm/state";
import planeClasses from "../../prose-attributes.json" with { type: "json" };
import { EditorView } from "@tiptap/pm/view";

const inline = (tag: string, alias?: string): MarkSpec => ({
  parseDOM: [tag, ...(alias ? [alias] : [])].map((name) => ({ tag: name })),
  toDOM: () => [tag, 0],
});

export function linkUrl(value: string) {
  const href = value.trim();
  return !/[\\\s]/u.test(href) && /^(?:https?:\/\/|mailto:|\/(?!\/)|#).+/iu.test(href) ? href : null;
}

export function localImage(src: string) {
  return /^\/api\/(?:public\/assets\/v2\/anchor\/[^/?#\\\s]+|assets\/v2\/workspaces\/[\w-]+\/projects\/[\da-f-]{36})\/[\da-f-]{36}\/?$/iu.test(src);
}

const classes: Record<string, string> = planeClasses;
const presentation = { class: { default: null }, style: { default: null } };
function presentationOf(el: HTMLElement) {
  const value = el.getAttribute("class"),
    style = el.getAttribute("style");
  return {
    class: value && classes[el.localName] === value ? value : null,
    style: style && /^text-align: *(?:left|right|center|justify);?$/iu.test(style) ? style : null,
  };
}
function block(tag: string, content: string): NodeSpec {
  return {
    group: "block",
    content,
    attrs: presentation,
    parseDOM: [{ tag, getAttrs: presentationOf }],
    toDOM: (n) => [tag, n.attrs, 0],
  };
}
export const schema = new Schema({
  nodes: {
    doc: { content: "block+" },
    paragraph: block("p", "inline*"),
    bulletList: block("ul", "listItem+"),
    heading: {
      content: "inline*",
      group: "block",
      defining: true,
      attrs: { ...presentation, level: { default: 2 } },
      parseDOM: [1, 2, 3, 4, 5, 6].map((level) => ({
        tag: "h" + level,
        getAttrs: (el: HTMLElement) => ({ ...presentationOf(el), level }),
      })),
      toDOM: (n) => ["h" + n.attrs.level, { class: n.attrs.class, style: n.attrs.style }, 0],
    },
    blockquote: block("blockquote", "block+"),
    horizontalRule: { group: "block", parseDOM: [{ tag: "hr" }], toDOM: () => ["hr"] },
    orderedList: {
      content: "listItem+",
      group: "block",
      attrs: { ...presentation, start: { default: 1 }, type: { default: null } },
      parseDOM: [
        {
          tag: "ol",
          getAttrs: (el) => ({
            ...presentationOf(el),
            start: Number(el.getAttribute("start") ?? 1),
            type: el.getAttribute("type"),
          }),
        },
      ],
      toDOM: (n) => [
        "ol",
        { class: n.attrs.class, start: n.attrs.start === 1 ? null : n.attrs.start, type: n.attrs.type },
        0,
      ],
    },
    listItem: { ...block("li", "paragraph block*"), group: undefined, defining: true },
    codeBlock: {
      content: "text*",
      group: "block",
      code: true,
      defining: true,
      marks: "",
      attrs: { languageClass: { default: null } },
      parseDOM: [
        {
          tag: "pre",
          preserveWhitespace: "full",
          getAttrs: (el) => ({ languageClass: el.firstElementChild?.getAttribute("class") ?? null }),
        },
      ],
      toDOM: (n) => ["pre", ["code", { class: n.attrs.languageClass }, 0]],
    },
    text: { group: "inline" },
    hardBreak: { inline: true, group: "inline", selectable: false, parseDOM: [{ tag: "br" }], toDOM: () => ["br"] },
    image: {
      inline: true,
      group: "inline",
      atom: true,
      attrs: { src: {}, alt: { default: null }, title: { default: null } },
      parseDOM: [
        {
          tag: "img[src]",
          getAttrs: (el) =>
            localImage(el.getAttribute("src") ?? "")
              ? { src: el.getAttribute("src"), alt: el.getAttribute("alt"), title: el.getAttribute("title") }
              : false,
        },
      ],
      toDOM: (n) => [
        "img",
        { src: localImage(n.attrs.src) ? n.attrs.src : undefined, alt: n.attrs.alt, title: n.attrs.title },
      ],
    },
  },
  marks: {
    bold: inline("strong", "b"),
    italic: inline("em", "i"),
    underline: inline("u"),
    strike: inline("s"),
    code: {
      code: true,
      attrs: { class: { default: null }, spellcheck: { default: null } },
      parseDOM: [
        {
          tag: "code",
          getAttrs: (el) => ({
            class: presentationOf(el).class,
            spellcheck: el.getAttribute("spellcheck") === "false" ? "false" : null,
          }),
        },
      ],
      toDOM: (m) => ["code", m.attrs, 0],
    },
    link: {
      attrs: {
        href: {},
        title: { default: null },
        target: { default: null },
        rel: { default: null },
        class: { default: null },
      },
      inclusive: false,
      parseDOM: [
        {
          tag: "a[href]",
          getAttrs: (el) => {
            const href = linkUrl(el.getAttribute("href") ?? "");
            return href
              ? {
                  href,
                  class: presentationOf(el).class,
                  title: el.getAttribute("title"),
                  target: el.getAttribute("target"),
                  rel: el.getAttribute("rel"),
                }
              : false;
          },
        },
      ],
      toDOM: (m) => ["a", { ...m.attrs, href: linkUrl(m.attrs.href), rel: m.attrs.rel ?? "noopener noreferrer" }, 0],
    },
  },
});

const htmlAttributes: Record<string, string[]> = Object.fromEntries(
  "br hr strong b em i u s blockquote pre".split(" ").map((tag) => [tag, []])
);
Object.assign(htmlAttributes, {
  a: ["href", "title", "target", "rel", "class"],
  ol: ["start", "type", "class"],
  ul: ["class"],
  li: ["class"],
  code: ["class", "spellcheck"],
  img: ["src", "alt", "title"],
});
for (const tag of ["p", "h1", "h2", "h3", "h4", "h5", "h6"]) htmlAttributes[tag] = ["class", "style"];

export function supportsHtml(html: string) {
  const root = document.createElement("template");
  root.innerHTML = html;
  return Array.from(root.content.querySelectorAll<HTMLElement>("*")).every((el) => {
    const tag = el.localName,
      attrs = htmlAttributes[tag];
    if (!attrs || Array.from(el.attributes).some((attr) => !attrs.includes(attr.name))) return false;
    const klass = el.getAttribute("class");
    if (el.closest("pre") && tag !== "pre")
      return (
        tag === "code" &&
        el.parentElement?.localName === "pre" &&
        !el.children.length &&
        (!klass || /^language-[a-z\d_+#.-]{1,48}$/iu.test(klass)) &&
        !el.hasAttribute("spellcheck")
      );
    if ((klass && presentationOf(el).class !== klass) || (el.hasAttribute("style") && !presentationOf(el).style))
      return false;
    if (tag === "a") return Boolean(linkUrl(el.getAttribute("href") ?? ""));
    if (tag === "img") return localImage(el.getAttribute("src") ?? "");
    if (tag === "code" && el.hasAttribute("spellcheck")) return el.getAttribute("spellcheck") === "false";
    return (
      tag !== "ol" ||
      ((!el.hasAttribute("start") || /^-?\d+$/u.test(el.getAttribute("start")!)) &&
        (!el.hasAttribute("type") || /^[1aAiI]$/u.test(el.getAttribute("type")!)))
    );
  });
}

export const markNames = ["bold", "italic", "underline", "strike", "code"] as const;
export const blockNames = ["paragraph", "heading", "bulletList", "orderedList", "blockquote", "codeBlock"] as const;
export type Format = (typeof markNames)[number] | (typeof blockNames)[number];
export const shortcuts: Record<string, string> = {
  "Mod-b": "bold",
  "Mod-i": "italic",
  "Mod-u": "underline",
  "Mod-`": "code",
};

export function active(view: EditorView, format: string) {
  const { selection, storedMarks } = view.state,
    mark = schema.marks[format];
  if (mark)
    return selection.empty
      ? !!mark.isInSet(storedMarks ?? selection.$from.marks())
      : view.state.doc.rangeHasMark(selection.from, selection.to, mark);
  for (let depth = selection.$from.depth; depth > 0; depth--)
    if (selection.$from.node(depth).type.name === format) return true;
  return false;
}
export function applyFormat(view: EditorView, key: Format, level = 2) {
  const type = schema.nodes[key];
  let command: Command;
  if (schema.marks[key]) command = toggleMark(schema.marks[key]);
  else if (key === "bulletList" || key === "orderedList")
    command = active(view, key) ? liftListItem(schema.nodes.listItem) : wrapInList(type);
  else if (key === "blockquote") command = active(view, key) ? lift : wrapIn(type);
  else command = setBlockType(type, key === "heading" ? { level } : undefined);
  command(view.state, view.dispatch);
  view.focus();
}
export function setLink(view: EditorView, value: string) {
  const href = linkUrl(value);
  if (!href) return false;
  const { state } = view,
    { from, to, empty } = state.selection,
    mark = schema.marks.link.create({ href, rel: "noopener noreferrer" });
  view.dispatch(
    empty ? state.tr.replaceSelectionWith(schema.text(href, [mark]), false) : state.tr.addMark(from, to, mark)
  );
  view.focus();
  return true;
}
export function insertMention(view: EditorView, label: string, href: string) {
  if (!linkUrl(href)) return;
  const mark = schema.marks.link.create({href, rel: "noopener noreferrer"});
  const tr = view.state.tr.replaceSelectionWith(schema.text("@"+label, [mark]), false);
  view.dispatch(tr.insert(tr.selection.to,schema.text(" ")).removeStoredMark(schema.marks.link).scrollIntoView());
  view.focus();
}
export function insertImage(view: EditorView, src: string, alt: string) {
  if (!localImage(src)) throw new Error("Invalid comment image URL");
  view.dispatch(view.state.tr.replaceSelectionWith(schema.nodes.image.create({ src, alt })).scrollIntoView());
  view.focus();
}

export function serializeRichDoc(doc: EditorState["doc"]): string {
  const root = document.createElement("div");
  root.append(DOMSerializer.fromSchema(schema).serializeFragment(doc.content));
  return root.innerHTML;
}

export function hasRichContent(doc: EditorState["doc"]): boolean {
  if (doc.textContent.trim()) return true;
  let found = false;
  doc.descendants(node => { if (node.type.name === "image") found = true; return !found; });
  return found;
}

export function openEditor(
  host: HTMLElement,
  initial: string,
  name: string,
  label: string,
  onEdit: (html: string, hasContent: boolean) => void,
  onSelection: () => void
) {
  const source = document.createElement("div");
  source.innerHTML = initial;
  const doc = ModelParser.fromSchema(schema).parse(source);
  const listItem = schema.nodes.listItem;
  const keys: Record<string, Command> = {
    ...Object.fromEntries(Object.entries(shortcuts).map(([key, mark]) => [key, toggleMark(schema.marks[mark])])),
    "Mod-z": undo,
    "Shift-Mod-z": redo,
    "Mod-y": redo,
    Enter: chainCommands(splitListItem(listItem), baseKeymap.Enter),
    Tab: sinkListItem(listItem),
    "Shift-Tab": liftListItem(listItem),
    "Shift-Enter": (state, dispatch) => {
      if (dispatch) dispatch(state.tr.replaceSelectionWith(schema.nodes.hardBreak.create()).scrollIntoView());
      return true;
    },
  };
  const state = EditorState.create({ doc, plugins: [history(), keymap(keys), keymap(baseKeymap), editorHighlight()] });
  const view = new EditorView(host, {
    state,
    attributes: { name, role: "textbox", "aria-label": label, "aria-multiline": "true", class: "issue-prose tiptap" },
    dispatchTransaction(tr) {
      view.updateState(view.state.apply(tr));
      if (tr.docChanged) {
        const equal = doc.eq(view.state.doc);
        onEdit(equal ? initial : serializeRichDoc(view.state.doc), hasRichContent(view.state.doc));
      }
      onSelection();
    },
  });
  return view;
}
