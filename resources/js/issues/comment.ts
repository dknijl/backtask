/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

export function commentHtml(text: string): string {
  return text
    .replaceAll("\r\n", "\n")
    .split("\n")
    .map((line) => {
      const safe = line.replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;");
      return "<p>" + safe + "</p>";
    })
    .join("");
}

export function readComment(html: string, fallback: string) {
  const template = document.createElement("template");
  template.innerHTML = html;
  const blocks = [...template.content.childNodes].filter(
    (node) => node.nodeType !== Node.TEXT_NODE || Boolean(node.textContent?.trim())
  );
  const plain =
    blocks.length > 0 &&
    blocks.every(
      (node) =>
        node instanceof HTMLParagraphElement &&
        node.getAttributeNames().every((name) => name === "class") &&
        [...node.childNodes].every((child) => child.nodeType === Node.TEXT_NODE || child instanceof HTMLBRElement)
    );
  if (!plain) return { text: fallback || template.content.textContent || "", editable: false };
  return {
    text: blocks
      .map((node) => [...node.childNodes].map((child) => (child.nodeName === "BR" ? "\n" : child.textContent)).join(""))
      .join("\n"),
    editable: true,
  };
}
