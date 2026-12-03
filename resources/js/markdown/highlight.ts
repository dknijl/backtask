/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import "../../css/code-highlight.css";
import { fitsHighlightLimits } from "./code-size.ts";

/** Enhance read-only Markdown after Svelte inserts or replaces its rendered HTML. */
export function highlightCode(container: HTMLElement) {
  const visited = new WeakSet<Element>();
  let active = true;
  async function decorate(code: HTMLElement, language: string) {
    const source = code.textContent ?? "";
    if (!source || !fitsHighlightLimits(source)) return;
    try {
      const { codeTokens } = await import("./tokens");
      const lines = await codeTokens(source, language);
      if (!lines || !active || !container.contains(code) || code.textContent !== source) return;
      const content = document.createDocumentFragment();
      lines.forEach((line, index) => {
        if (index) content.append("\n");
        for (const token of line) {
          const span = document.createElement("span");
          span.textContent = token.content;
          if (token.variants.light.color) span.style.setProperty("--code-light", token.variants.light.color);
          if (token.variants.dark.color) span.style.setProperty("--code-dark", token.variants.dark.color);
          content.append(span);
        }
      });
      code.replaceChildren(content);
      code.parentElement?.classList.add("plane-highlighted-code");
    } catch {
      // The sanitized, readable source stays in place if a grammar cannot load.
    }
  }
  function scan() {
    for (const code of container.querySelectorAll<HTMLElement>("pre > code")) {
      if (visited.has(code) || code.isContentEditable) continue;
      const language =
        Array.from(code.classList)
          .find((name) => name.startsWith("language-"))
          ?.slice(9) ||
        code.dataset.language ||
        code.parentElement?.dataset.language;
      if (!language) continue;
      visited.add(code);
      void decorate(code, language);
    }
  }
  const observer = new MutationObserver(scan);
  observer.observe(container, { childList: true, subtree: true });
  scan();
  return {
    destroy() {
      active = false;
      observer.disconnect();
    },
  };
}
