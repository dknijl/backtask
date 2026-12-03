/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import { Schema, type AttributeSpec, type MarkSpec, type NodeSpec } from "@tiptap/pm/model";
import source from "../../../native/document-codec/src/page-schema.json" with { type: "json" };

function defaults(spec: { attrs: Record<string, unknown[]> }): Record<string, AttributeSpec> {
  return Object.fromEntries(
    Object.entries(spec.attrs).map(([key, [value, , presence]]) => [
      key,
      { default: presence === "omit" ? undefined : value },
    ])
  );
}

export function safeUrl(value: unknown, image = false): string | undefined {
  if (typeof value !== "string" || /[\\\s]/u.test(value)) return;
  if (/^https?:\/\//iu.test(value) || /^\/(?!\/)/u.test(value) || (!image && /^(mailto:|#)/iu.test(value)))
    return value;
}

export const uuidPattern = /^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/iu;
export function imageUrl(value: unknown) {
  if (typeof value === "string" && uuidPattern.test(value) && typeof location !== "undefined") {
    const route = location.pathname.match(/^\/([^/]+)\/projects\/([^/]+)\/pages(?:\/|$)/u);
    if (route) return "/api/assets/v2/workspaces/" + route[1] + "/projects/" + route[2] + "/" + value + "/";
  }
  return safeUrl(value, true);
}
export const emojiMap = source.emoji as Record<string, string>;
export function emojiText(name: unknown) {
  const key = String(name);
  return Object.hasOwn(emojiMap, key) ? emojiMap[key] : ":" + key + ":";
}
export function colorStyle(value: unknown) {
  return typeof value === "string" &&
    /^(?:#(?:[\da-f]{3,4}|[\da-f]{6}|[\da-f]{8})|(?:rgb|hsl)a?\([\d .,/%]+\)|var\(--[\w-]+\))$/iu.test(value)
    ? value
    : undefined;
}
function entityNode(name: "mention" | "issue-embed-component", inline: boolean): NodeSpec {
  const tag = inline ? "mention-component" : name;
  return {
    group: inline ? "inline" : "block",
    inline,
    atom: true,
    attrs: defaults(source.nodes[name]),
    parseDOM: [
      {
        tag,
        getAttrs: (el) =>
          Object.fromEntries(
            Object.keys(source.nodes[name].attrs)
              .filter((key) => el.hasAttribute(key))
              .map((key) => [key, el.getAttribute(key)])
          ),
      },
    ],
    toDOM: (n) => [
      inline ? "span" : "div",
      {
        "data-entity": n.attrs.entity_name ?? (inline ? "user_mention" : "issue"),
        "data-id": n.attrs.entity_identifier,
        "data-project": n.attrs.project_identifier,
        "data-embed": inline ? null : "",
      },
    ],
  };
}
const align = (n: { attrs: Record<string, unknown> }) =>
  ["left", "right", "center", "justify"].includes(String(n.attrs.textAlign)) ? { style: "text-align: " + n.attrs.textAlign } : {};
const block = (tag: string, content: string): NodeSpec => ({
  content,
  group: "block",
  parseDOM: [{ tag }],
  toDOM: () => [tag, 0],
});
const textMark = (tag: string, extra?: string): MarkSpec => ({
  parseDOM: [tag, ...(extra ? [extra] : [])].map((name) => ({ tag:name })),
  toDOM: () => [tag, 0],
});
function imageNode(name: "image" | "imageComponent"): NodeSpec {
  return {
    group: "block",
    atom: true,
    draggable: true,
    attrs: defaults(source.nodes[name]),
    parseDOM: [
      {
        tag: name === "image" ? "img[src]:not([data-page-image])" : "img[data-page-image], image-component",
        getAttrs: (el) => {
          const raw = el.getAttribute("src");
          const src = raw && uuidPattern.test(raw) ? raw : safeUrl(raw, true);
          return src
            ? {
                src,
                alt: el.getAttribute("alt"),
                title: el.getAttribute("title"),
                ...Object.fromEntries(
                  ["width", "height", "id", "alignment", "status"]
                    .filter((k) => k in source.nodes[name].attrs && el.hasAttribute(k))
                    .map((k) => [k, el.getAttribute(k)])
                ),
              }
            : false;
        },
      },
    ],
    toDOM: (n) => [
      "img",
      {
        src: imageUrl(n.attrs.src),
        alt: n.attrs.alt ?? "",
        title: n.attrs.title,
        width: n.attrs.width,
        height: n.attrs.height,
        "data-page-image": name === "imageComponent" ? "" : null,
        "data-alignment": n.attrs.alignment,
      },
    ],
  };
}
function tableStyle(attrs: Record<string, unknown>) {
  return [
    ["background-color", colorStyle(attrs.background)],
    ["color", colorStyle(attrs.textColor)],
  ]
    .filter(([, v]) => v)
    .map(([k, v]) => k + ":" + v)
    .join(";");
}
function cell(name: "tableCell" | "tableHeader", tag: string): NodeSpec {
  return {
    content: "block+",
    attrs: defaults(source.nodes[name]),
    isolating: true,
    parseDOM: [
      {
        tag,
        getAttrs: (el) => ({
          colspan: Number(el.getAttribute("colspan")) || 1,
          rowspan: Number(el.getAttribute("rowspan")) || 1,
        }),
      },
    ],
    toDOM: (n) => [tag, { colspan: n.attrs.colspan, rowspan: n.attrs.rowspan, style: tableStyle(n.attrs) }, 0],
  };
}

export const bodySchema = new Schema({
  nodes: {
    doc: { content: "block+" },
    text: { group: "inline" },
    paragraph: {
      ...block("p", "inline*"),
      attrs: defaults(source.nodes.paragraph),
      parseDOM: [{ tag: "p", getAttrs: (el) => ({ textAlign: el.style.textAlign || null }) }],
      toDOM: (n) => ["p", align(n), 0],
    },
    heading: {
      group: "block",
      content: "inline*",
      attrs: defaults(source.nodes.heading),
      defining: true,
      parseDOM: [1, 2, 3, 4, 5, 6].map((level) => ({
        tag: "h" + level,
        getAttrs: (el) => ({ level, textAlign: el.style.textAlign || null }),
      })),
      toDOM: (n) => ["h" + n.attrs.level, align(n), 0],
    },
    blockquote: { ...block("blockquote", "block+"), defining: true },
    bulletList: { ...block("ul", "listItem+"), parseDOM: [{ tag: "ul:not([data-type=taskList])" }] },
    orderedList: {
      ...block("ol", "listItem+"),
      attrs: defaults(source.nodes.orderedList),
      parseDOM: [
        {
          tag: "ol",
          getAttrs: (el) => ({ start: Number(el.getAttribute("start")) || 1, type: el.getAttribute("type") }),
        },
      ],
      toDOM: (n) => ["ol", { start: n.attrs.start, type: n.attrs.type }, 0],
    },
    listItem: {
      content: "paragraph block*",
      defining: true,
      parseDOM: [{ tag: "li:not([data-type=taskItem])" }],
      toDOM: () => ["li", 0],
    },
    taskList: {
      ...block("ul", "taskItem+"),
      parseDOM: [{ tag: 'ul[data-type="taskList"]' }],
      toDOM: () => ["ul", { "data-type": "taskList" }, 0],
    },
    taskItem: {
      content: "paragraph block*",
      attrs: defaults(source.nodes.taskItem),
      defining: true,
      parseDOM: [
        {
          tag: 'li[data-type="taskItem"]',
          getAttrs: (n) => ({ checked: n.dataset.checked === "true" }),
          contentElement: "div",
        },
      ],
      toDOM: (n) => [
        "li",
        { "data-type": "taskItem", "data-checked": String(n.attrs.checked) },
        ["label", { contenteditable: "false" }, ["input", { type: "checkbox", checked: n.attrs.checked ? "" : null }]],
        ["div", 0],
      ],
    },
    codeBlock: {
      group: "block",
      content: "text*",
      code: true,
      marks: "",
      defining: true,
      attrs: defaults(source.nodes.codeBlock),
      parseDOM: [
        {
          tag: "pre",
          preserveWhitespace: "full",
          getAttrs: (el) => ({ language: el.firstElementChild?.className.match(/language-([\w+#.-]+)/u)?.[1] ?? null }),
        },
      ],
      toDOM: (n) => ["pre", ["code", { class: n.attrs.language ? "language-" + n.attrs.language : null }, 0]],
    },
    horizontalRule: {
      group: "block",
      parseDOM: [{ tag: "hr" }, { tag: 'div[data-type="horizontalRule"]' }],
      toDOM: () => ["hr"],
    },
    hardBreak: { group: "inline", inline: true, selectable: false, parseDOM: [{ tag: "br" }], toDOM: () => ["br"] },
    mention: entityNode("mention", true),
    "issue-embed-component": entityNode("issue-embed-component", false),
    emoji: {
      group: "inline",
      inline: true,
      atom: true,
      attrs: defaults(source.nodes.emoji),
      parseDOM: [{ tag: 'span[data-type="emoji"]', getAttrs: (el) => ({ name: el.dataset.name ?? null }) }],
      toDOM: (n) => ["span", { "data-type": "emoji", "data-name": n.attrs.name }, emojiText(n.attrs.name)],
    },
    calloutComponent: {
      group: "block",
      content: "block+",
      attrs: defaults(source.nodes.calloutComponent),
      defining: true,
      parseDOM: [
        {
          tag: 'div[data-block-type="callout-component"]',
          getAttrs: (el) =>
            Object.fromEntries(
              Object.keys(source.nodes.calloutComponent.attrs)
                .filter((k) => el.hasAttribute(k))
                .map((k) => [k, el.getAttribute(k)])
            ),
        },
      ],
      toDOM: (n) => [
        "aside",
        {
          "data-block-type": "callout-component",
          "data-symbol":
            n.attrs["data-logo-in-use"] === "icon"
              ? "ⓘ"
              : String.fromCodePoint(
                  ...String(n.attrs["data-emoji-unicode"] ?? "128161")
                    .split("-")
                    .map((x) => Number(x))
                    .filter((x) => Number.isInteger(x) && x >= 0 && x <= 0x10ffff)
                    .slice(0, 12)
                ),
          style: colorStyle(n.attrs["data-background"]) ? "background-color:" + n.attrs["data-background"] : undefined,
        },
        0,
      ],
    },
    image: imageNode("image"),
    imageComponent: imageNode("imageComponent"),
    table: {
      group: "block",
      content: "tableRow+",
      isolating: true,
      parseDOM: [{ tag: "table" }],
      toDOM: () => ["table", ["tbody", 0]],
    },
    tableRow: {
      content: "(tableCell | tableHeader)*",
      attrs: defaults(source.nodes.tableRow),
      parseDOM: [{ tag: "tr" }],
      toDOM: (n) => ["tr", { style: tableStyle(n.attrs) }, 0],
    },
    tableHeader: cell("tableHeader", "th"),
    tableCell: cell("tableCell", "td"),
  },
  marks: {
    link: {
      attrs: defaults(source.marks.link),
      inclusive: false,
      parseDOM: [
        {
          tag: "a[href]",
          getAttrs: (el) => {
            const href = safeUrl(el.getAttribute("href"));
            return href ? { href } : false;
          },
        },
      ],
      toDOM: (n) => ["a", { href: safeUrl(n.attrs.href), rel: "noopener noreferrer", target: "_blank" }, 0],
    },
    textStyle: { toDOM: () => ["span", 0] },
    bold: textMark("strong", "b"),
    italic: textMark("em", "i"),
    strike: textMark("s", "del"),
    underline: textMark("u"),
    code: { ...textMark("code"), code: true },
    customColor: {
      attrs: defaults(source.marks.customColor),
      parseDOM: [
        {
          tag: "span[data-text-color],span[data-background-color]",
          getAttrs: (el) => ({
            color: el.dataset.textColor ?? null,
            backgroundColor: el.dataset.backgroundColor ?? null,
          }),
        },
      ],
      toDOM: (mark) => [
        "span",
        {
          "data-text-color": mark.attrs.color,
          "data-background-color": mark.attrs.backgroundColor,
          style: [
            ["color", colorStyle(mark.attrs.color)],
            ["background-color", colorStyle(mark.attrs.backgroundColor)],
          ]
            .filter(([, v]) => v)
            .map(([k, v]) => k + ":" + v)
            .join(";"),
        },
        0,
      ],
    },
  },
});
export const titleSchema = new Schema({
  nodes: {
    doc: { content: "heading" },
    heading: {
      content: "text*",
      marks: "",
      attrs: { level: { default: 1 } },
      parseDOM: [{ tag: "h1" }],
      toDOM: () => ["h1", 0],
    },
    text: {},
  },
});
