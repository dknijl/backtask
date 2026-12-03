/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import type { Node } from "@tiptap/pm/model";
import { bodySchema, safeUrl, emojiText } from "./schema.ts";
import { markdownDestination, markdownText as escape } from "../markdown/escape.ts";
const fence = (raw: string, min: number) =>
  "`".repeat(Math.max(min, 1 + Math.max(0, ...Array.from(raw.matchAll(/`+/gu), (m) => m[0].length))));
function markdown(node: Node): string {
  if (node.isText) {
    let text = node.text ?? "";
    if (node.marks.some((m) => m.type.name === "code")) {
      const ticks = fence(text, 1);
      text = ticks + " " + text + " " + ticks;
    } else text = escape(text);
    for (const mark of node.marks.toReversed()) {
      const key = mark.type.name;
      if (key === "bold") text = "**" + text + "**";
      else if (key === "italic") text = "_" + text + "_";
      else if (key === "strike") text = "~~" + text + "~~";
      else if (key === "underline") text = "<u>" + text + "</u>";
      else if (key === "link" && safeUrl(mark.attrs.href))
        text = "[" + text + "](" + markdownDestination(mark.attrs.href, mark.attrs.title) + ")";
    }
    return text;
  }
  const items: string[] = [];
  node.forEach((child) => items.push(markdown(child)));
  switch (node.type.name) {
    case "hardBreak":
      return "  \n";
    case "horizontalRule":
      return "---";
    case "paragraph":
      return items.join("");
    case "heading":
      return "#".repeat(node.attrs.level) + " " + items.join("");
    case "emoji":
      return emojiText(node.attrs.name);
    case "mention":
      return "@" + escape(String(node.attrs.entity_identifier ?? ""));
    case "issue-embed-component":
      return (
        "[" +
        escape(String(node.attrs.entity_name ?? "issue")) +
        "](/" +
        encodeURIComponent(node.attrs.workspace_identifier ?? "") +
        "/projects/" +
        encodeURIComponent(node.attrs.project_identifier ?? "") +
        "/issues/?issue=" +
        encodeURIComponent(node.attrs.entity_identifier ?? "") +
        ")"
      );
    case "calloutComponent":
    case "blockquote":
      return items
        .join("\n\n")
        .split("\n")
        .map((line) => "> " + line)
        .join("\n");
    case "codeBlock": {
      const ticks = fence(node.textContent, 3);
      return ticks + (node.attrs.language ?? "") + "\n" + node.textContent + "\n" + ticks;
    }
    case "taskList":
    case "bulletList":
    case "orderedList":
      return items
        .map((child, i) => {
          const prefix =
            node.type.name === "orderedList"
              ? String(node.attrs.start + i) + ". "
              : node.type.name === "taskList"
                ? "- [" + (node.child(i).attrs.checked ? "x" : " ") + "] "
                : "- ";
          return prefix + child.replaceAll("\n", "\n" + " ".repeat(prefix.length));
        })
        .join("\n");
    case "image":
    case "imageComponent":
      return "![" + escape(node.attrs.alt ?? "") + "](" + markdownDestination(String(node.attrs.src ?? ""), node.attrs.title) + ")";
    case "tableRow":
      return "| " + items.map((i) => i.replaceAll("\n", "<br>")).join(" | ") + " |";
    case "table":
      return items.length
        ? [items[0], "| " + "--- | ".repeat(node.firstChild?.childCount ?? 0).trimEnd(), ...items.slice(1)].join("\n")
        : "";
    default:
      return items.join("\n\n");
  }
}
export function pageMarkdown(name: string, document: unknown) {
  const node = bodySchema.nodeFromJSON(document);
  node.check();
  return "# " + escape(name) + "\n\n" + markdown(node) + "\n";
}

export function documentDiffText(json: unknown, plain: string) {
  try {
    const doc = bodySchema.nodeFromJSON(json);
    doc.check();
    return markdown(doc);
  } catch {
    return plain;
  }
}
