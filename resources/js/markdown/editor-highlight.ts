/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import type { Node } from "@tiptap/pm/model";
import { Plugin, PluginKey } from "@tiptap/pm/state";
import { Decoration, DecorationSet } from "@tiptap/pm/view";

const key = new PluginKey<DecorationSet>("planeCodeHighlight");

/** Decorations affect only the view; the saved HTML and collaborative document contain plain code. */
export function editorHighlight() {
  return new Plugin<DecorationSet>({
    key,
    state: {
      init: () => DecorationSet.empty,
      apply: (tr, previous) => tr.getMeta(key) ?? previous.map(tr.mapping, tr.doc),
    },
    props: { decorations: (state) => key.getState(state) },
    view(view) {
      let timer: ReturnType<typeof setTimeout>;
      let closed = false;
      const cache = new WeakMap<Node, { from: number; to: number; style: string }[] | null>();
      async function render() {
        const doc = view.state.doc;
        const blocks: { node: Node; pos: number; language: string }[] = [];
        doc.descendants((node, pos) => {
          if (node.type.name !== "codeBlock") return;
          const language =
            node.attrs.language || /(?:^|\s)language-([^\s]+)/u.exec(node.attrs.languageClass ?? "")?.[1];
          if (language && node.content.size && node.content.size <= 65_536) blocks.push({ node, pos, language });
          return false;
        });
        if (!blocks.length) {
          if (key.getState(view.state)?.find().length) view.dispatch(view.state.tr.setMeta(key, DecorationSet.empty));
          return;
        }
        const { codeTokens } = await import("./tokens");
        const result: Decoration[] = [];
        for (const { node, pos, language } of blocks) {
          if (closed || doc !== view.state.doc) return;
          let spans = cache.get(node);
          if (spans === undefined) {
            const lines = await codeTokens(node.textContent, language);
            spans = null;
            if (lines) {
              spans = [];
              for (const line of lines)
                for (const token of line) {
                  if (!token.content.length) continue;
                  const light = token.variants.light.color,
                    dark = token.variants.dark.color;
                  const from = 1 + token.offset;
                  if (light && dark)
                    spans.push({
                      from,
                      to: from + token.content.length,
                      style: `--code-light:${light};--code-dark:${dark}`,
                    });
                }
            }
            cache.set(node, spans);
          }
          if (spans) {
            result.push(Decoration.node(pos, pos + node.nodeSize, { class: "plane-highlighted-code" }));
            for (const span of spans)
              result.push(
                Decoration.inline(pos + span.from, pos + span.to, { class: "plane-code-token", style: span.style })
              );
          }
        }
        if (!closed && doc === view.state.doc) {
          view.dispatch(view.state.tr.setMeta(key, DecorationSet.create(doc, result)).setMeta("addToHistory", false));
        }
      }
      function schedule() {
        clearTimeout(timer);
        timer = setTimeout(() => {
          void render().catch(() => {
            /* Allow plain code on grammar load failure. */
          });
        }, 120);
      }
      schedule();
      return {
        update(current, previous) {
          if (current.state.doc !== previous.doc) schedule();
        },
        destroy() {
          closed = true;
          clearTimeout(timer);
        },
      };
    },
  });
}
