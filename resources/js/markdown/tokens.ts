/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import { createHighlighterCore } from "shiki/core";
import { createOnigurumaEngine } from "shiki/engine/oniguruma";
import { bundledLanguages, type BundledLanguage } from "shiki/langs";
import githubLight from "shiki/themes/github-light-high-contrast.mjs";
import githubDark from "shiki/themes/github-dark-high-contrast.mjs";
import { fitsHighlightLimits } from "./code-size.ts";

const highlighter = createHighlighterCore({
  themes: [githubLight, githubDark],
  langs: [],
  engine: createOnigurumaEngine(import("shiki/wasm")),
});

export async function codeTokens(source: string, language: string) {
  const lang = language.toLowerCase() as BundledLanguage;
  if (!Object.hasOwn(bundledLanguages, lang) || !fitsHighlightLimits(source)) return null;
  const shiki = await highlighter;
  if (!shiki.getLoadedLanguages().includes(lang)) await shiki.loadLanguage(bundledLanguages[lang]);
  return shiki.codeToTokensWithThemes(source, {
    lang,
    themes: { light: "github-light-high-contrast", dark: "github-dark-high-contrast" },
  });
}
