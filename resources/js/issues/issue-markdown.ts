/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import MarkdownIt from "markdown-it";
import {
  defaultMarkdownParser,
  defaultMarkdownSerializer,
  MarkdownParser,
  MarkdownSerializer,
} from "prosemirror-markdown";
import type { Node } from "@tiptap/pm/model";
import { linkUrl, localImage, schema } from "./rich-text.ts";
import { markdownDestination, markdownText } from "../markdown/escape.ts";

const lexer = new MarkdownIt("commonmark", { html: false }).enable("strikethrough");
lexer.validateLink = (href) => Boolean(linkUrl(href));
lexer.core.ruler.after("inline", "work-item-images", (state) => {
  for (const block of state.tokens) {
    for (const token of block.children ?? []) {
      if (token.type !== "image") continue;
      const src = token.attrGet("src") ?? "";
      if (!localImage(src)) {
        token.type = "text";
        token.content = `![${token.content}](${src})`;
      }
    }
  }
});

const parser = new MarkdownParser(schema, lexer, {
  ...defaultMarkdownParser.tokens,
  image: {
    node: "image",
    getAttrs: (token) => ({
      src: token.attrGet("src"),
      alt: (token.children ?? [])
        .map((part) => (part.type === "softbreak" || part.type === "hardbreak" ? " " : part.content))
        .join(""),
      title: token.attrGet("title"),
    }),
  },
  bullet_list: { block: "bulletList" },
  ordered_list: { block: "orderedList", getAttrs: (token) => ({ start: Number(token.attrGet("start") ?? 1) }) },
  list_item: { block: "listItem" },
  code_block: { block: "codeBlock", noCloseToken: true },
  fence: {
    block: "codeBlock",
    noCloseToken: true,
    getAttrs: (token) => {
      const lang = token.info.trim().split(/\s/u, 1)[0];
      return { languageClass: /^[a-z\d_+#.-]{1,48}$/iu.test(lang) ? "language-" + lang : null };
    },
  },
  hardbreak: { node: "hardBreak" },
  hr: { node: "horizontalRule" },
  em: { mark: "italic" },
  strong: { mark: "bold" },
  s: { mark: "strike" },
  link: {
    mark: "link",
    getAttrs: (token) => ({ href: token.attrGet("href"), title: token.attrGet("title"), rel: "noopener noreferrer" }),
  },
});

const { nodes, marks } = defaultMarkdownSerializer;
const serializer = new MarkdownSerializer(
  {
    ...nodes,
    text(state, node) {
      state.text(markdownText(node.text ?? ""), false);
    },
    image(state, node) {
      state.write("![" + markdownText(node.attrs.alt ?? "") + "](" + markdownDestination(node.attrs.src, node.attrs.title) + ")");
    },
    horizontalRule: nodes.horizontal_rule,
    bulletList: nodes.bullet_list,
    hardBreak: nodes.hard_break,
    listItem: nodes.list_item,
    orderedList(state, node) {
      const width = String(node.attrs.start + node.childCount - 1).length;
      state.renderList(node, " ".repeat(width + 2), (i) => String(node.attrs.start + i).padStart(width) + ". ");
    },
    codeBlock(state, node) {
      let width = 3;
      for (const match of node.textContent.matchAll(/`+/gu)) width = Math.max(width, match[0].length + 1);
      const ticks = "`".repeat(width);
      const language = (node.attrs.languageClass ?? "").replace(/^language-/u, "");
      state.write(ticks + language + "\n");
      state.text(node.textContent, false);
      state.write("\n" + ticks);
      state.closeBlock(node);
    },
  },
  {
    ...marks,
    link: {
      open: "[",
      close: (_state, mark) => "](" + markdownDestination(mark.attrs.href, mark.attrs.title) + ")",
      mixable: true,
    },
    bold: marks.strong,
    italic: marks.em,
    strike: { open: "~~", close: "~~", mixable: true, expelEnclosingWhitespace: true },
  },
  { hardBreakNodeName: "hardBreak" }
);

export function parseIssueMarkdown(text: string): Node {
  return parser.parse(text);
}

/** Offer source editing only when conversion retains every node, mark and attribute. */
export function issueMarkdownSource(doc: Node): string | null {
  try {
    const source = serializer.serialize(doc, { tightLists: true });
    return parseIssueMarkdown(source).eq(doc) ? source : null;
  } catch {
    return null;
  }
}
