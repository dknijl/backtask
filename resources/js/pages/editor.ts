/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import { editorHighlight } from "../markdown/editor-highlight.ts";
import { baseKeymap, chainCommands, exitCode, lift, setBlockType, toggleMark, wrapIn } from "@tiptap/pm/commands";
import { keymap } from "@tiptap/pm/keymap";
import { liftListItem, sinkListItem, splitListItem, wrapInList } from "@tiptap/pm/schema-list";
import { EditorState, NodeSelection, Plugin, Selection, type Command } from "@tiptap/pm/state";
import { Fragment, Slice, type Node as PageNode, type Schema } from "@tiptap/pm/model";
import { EditorView, type NodeViewConstructor } from "@tiptap/pm/view";
import { initProseMirrorDoc, redo, undo, ySyncPlugin, yUndoPlugin } from "@tiptap/y-tiptap";
import * as Y from "yjs";
import { bodySchema, titleSchema, safeUrl } from "./schema.ts";

export const markNames = ["bold", "italic", "underline", "strike", "code"] as const;
export const blockNames = [
  "paragraph",
  "h1",
  "h2",
  "h3",
  "bulletList",
  "orderedList",
  "taskList",
  "blockquote",
  "calloutComponent",
  "codeBlock",
  "horizontalRule",
  "table",
] as const;
export type MarkName = (typeof markNames)[number];
export type BlockName = (typeof blockNames)[number];
export function markActive(view: EditorView, key: MarkName) {
  const { from, to, empty, $from } = view.state.selection;
  const mark = bodySchema.marks[key];
  return empty
    ? Boolean(mark.isInSet(view.state.storedMarks ?? $from.marks()))
    : view.state.doc.rangeHasMark(from, to, mark);
}
const nodes = bodySchema.nodes;
const listCommands = (builder: typeof splitListItem) => chainCommands(builder(nodes.taskItem), builder(nodes.listItem));

export function pageEditor(
  host: HTMLElement,
  document: Y.Doc,
  field: "default" | "title",
  label: string,
  hooks: {
    slash?: () => void;
    selection?: () => void;
    mention?: () => void;
    nodeViews?: Record<string, NodeViewConstructor>;
  } = {}
) {
  const title = field === "title",
    schema = title ? titleSchema : bodySchema;
  const fragment = document.getXmlFragment(field);
  const initial = initProseMirrorDoc(fragment, schema);
  const plugins = [
    ySyncPlugin(fragment, { mapping: initial.mapping }),
    yUndoPlugin(),
    keymap({ "Mod-z": undo, "Mod-y": redo, "Shift-Mod-z": redo }),
    keymap(
      title
        ? { Enter: () => true }
        : {
            "Mod-b": toggleMark(schema.marks.bold),
            "Mod-i": toggleMark(schema.marks.italic),
            "Mod-u": toggleMark(schema.marks.underline),
            Enter: listCommands(splitListItem),
            Tab: listCommands(sinkListItem),
            "Shift-Tab": listCommands(liftListItem),
            "Shift-Enter": chainCommands(exitCode, (state, dispatch) => {
              dispatch?.(state.tr.replaceSelectionWith(nodes.hardBreak.create()).scrollIntoView());
              return true;
            }),
          }
    ),
    keymap(baseKeymap),
  ];
  if (!title) plugins.push(editorHighlight());
  if (hooks.selection) plugins.push(new Plugin({ view: () => ({ update: () => hooks.selection?.() }) }));
  if (title) plugins.push(new Plugin({ filterTransaction: (tr) => tr.doc.textContent.length <= 255 }));
  return new EditorView(host, {
    state: EditorState.create({ schema, doc: initial.doc, plugins }),
    nodeViews: hooks.nodeViews,
    attributes: { role: "textbox", "aria-label": label, "aria-multiline": title ? "false" : "true" },
    handleKeyDown(view, event) {
      if (
        !title &&
        !event.isComposing &&
        event.key === "@" &&
        view.state.selection.empty &&
        hooks.mention &&
        /(?:^|\s)$/u.test(view.state.selection.$from.parent.textBetween(0, view.state.selection.$from.parentOffset))
      ) {
        hooks.mention();
        return true;
      }
      if (
        !title &&
        !event.isComposing &&
        event.key === "/" &&
        view.state.selection.empty &&
        !view.state.selection.$from.parent.textContent &&
        hooks.slash
      ) {
        hooks.slash();
        return true;
      }
      return false;
    },
    handleClick(view, pos, event) {
      if (title || !view.editable || !(event.target instanceof HTMLInputElement) || event.target.type !== "checkbox")
        return false;
      const li = event.target.closest('li[data-type="taskItem"]');
      if (!li) return false;
      const start = view.posAtDOM(li, 0) - 1,
        item = view.state.doc.nodeAt(start);
      if (item?.type !== nodes.taskItem) return false;
      view.dispatch(view.state.tr.setNodeMarkup(start, undefined, { ...item.attrs, checked: !item.attrs.checked }));
      return true;
    },
  });
}
function run(view: EditorView, command: Command) {
  const ok = command(view.state, view.dispatch);
  view.focus();
  return ok;
}
export function insertPageContent(state: EditorState, nodes: Fragment | PageNode | readonly PageNode[]) {
  const tr = state.tr;
  const content = new Slice(Fragment.from(nodes), 0, 0);
  if (!(state.selection instanceof NodeSelection)) return tr.replaceSelection(content);
  // Inserting an image at the end of a page leaves that image selected.
  const after = state.selection.to;
  tr.replaceRange(after, after, content);
  return tr.setSelection(Selection.near(tr.doc.resolve(tr.mapping.map(after)), -1));
}
export function formatBody(view: EditorView, mark: MarkName) {
  return run(view, toggleMark(bodySchema.marks[mark]));
}
export function applyBlock(view: EditorView, key: BlockName) {
  if (key === "paragraph" || key === "codeBlock") return run(view, setBlockType(nodes[key]));
  if (key === "h1" || key === "h2" || key === "h3")
    return run(view, setBlockType(nodes.heading, { level: Number(key.slice(1)) }));
  if (key === "blockquote" || key === "calloutComponent") return run(view, wrapIn(nodes[key]));
  if (key === "table") {
    const row = (header: boolean) =>
      nodes.tableRow.create(
        null,
        [1, 2].map(() => nodes[header ? "tableHeader" : "tableCell"].createAndFill()!)
      );
    view.dispatch(
      view.state.tr.replaceSelectionWith(nodes.table.create(null, [row(true), row(false)])).scrollIntoView()
    );
  } else if (key === "horizontalRule")
    view.dispatch(view.state.tr.replaceSelectionWith(nodes.horizontalRule.create()).scrollIntoView());
  else {
    const { $from } = view.state.selection;
    for (let depth = $from.depth; depth > 0; depth--)
      if ($from.node(depth).type === nodes[key]) return run(view, chainCommands(listCommands(liftListItem), lift));
    return run(view, wrapInList(nodes[key]));
  }
  view.focus();
  return true;
}
export function applyLink(view: EditorView, value: string) {
  const href = safeUrl(value);
  if (!href) throw new Error("Invalid URL");
  const { from, to, empty } = view.state.selection,
    mark = bodySchema.marks.link.create({ href });
  const tr = view.state.tr;
  view.dispatch(empty ? tr.replaceSelectionWith(bodySchema.text(href, [mark])) : tr.addMark(from, to, mark));
  view.focus();
}
export function insertImage(view: EditorView, id: string, src: string, alt: string) {
  if (!safeUrl(src, true)) throw new Error("Invalid image URL");
  const image = nodes.imageComponent.create({ id, src, alt, status: "uploaded" });
  view.dispatch(insertPageContent(view.state, image).scrollIntoView());
  view.focus();
}
export function versionContent(snapshot: string) {
  const history = new Y.Doc();
  try {
    Y.applyUpdate(
      history,
      Uint8Array.from(atob(snapshot), (c) => c.charCodeAt(0))
    );
    const read = (field: string, schema: Schema) => {
      const fragment = history.getXmlFragment(field);
      if (!fragment.length) return null;
      const value = initProseMirrorDoc(fragment, schema).doc;
      value.check();
      return value;
    };
    return { body: read("default", bodySchema), title: read("title", titleSchema) };
  } finally {
    history.destroy();
  }
}

export function colorBody(view: EditorView, key: "color" | "backgroundColor", color: string) {
  if (!/^#[0-9a-f]{6}$/iu.test(color)) return;
  const { from, to, empty, $from } = view.state.selection,
    mark = bodySchema.marks.customColor;
  const attrs = mark.isInSet(view.state.storedMarks ?? $from.marks())?.attrs ?? {};
  const selected = mark.create({ ...attrs, [key]: color }),
    tr = view.state.tr;
  view.dispatch(empty ? tr.addStoredMark(selected) : tr.addMark(from, to, selected));
  view.focus();
}
export function insertEntity(
  view: EditorView,
  type: string,
  id: string,
  slug: string,
  project: string,
  embed: boolean
) {
  const node = embed ? nodes["issue-embed-component"] : nodes.mention;
  const data = {
    id: crypto.randomUUID(),
    entity_identifier: id,
    entity_name: type,
    ...(embed ? { workspace_identifier: slug, project_identifier: project } : {}),
  };
  view.dispatch(view.state.tr.replaceSelectionWith(node.create(data)).scrollIntoView());
  view.focus();
}
