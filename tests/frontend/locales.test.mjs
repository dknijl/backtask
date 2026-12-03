/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import assert from "node:assert/strict";
import { readdir, readFile } from "node:fs/promises";
import test from "node:test";
import {
  DEFAULT_LANGUAGE,
  FALLBACK_LANGUAGE,
  SUPPORTED_LANGUAGES,
} from "../../resources/js/i18n/constants/language.ts";
import { NAMESPACES } from "../../resources/js/i18n/constants/namespaces.ts";

const root = new URL("../../resources/js/i18n/locales/", import.meta.url);

function keys(value, prefix = "") {
  return Object.entries(value)
    .flatMap(([name, child]) => {
      const key = prefix + name;
      return child && typeof child === "object" && !Array.isArray(child) ? keys(child, key + ".") : [key];
    })
    .sort();
}

async function namespaceKeys(language, namespace) {
  return keys(JSON.parse(await readFile(new URL(language + "/" + namespace + ".json", root), "utf8")));
}

test("every selectable language supplies the same translations in each loaded namespace as English", async () => {
  const languages = SUPPORTED_LANGUAGES.map(({ value }) => value).sort();
  assert.ok(languages.includes(DEFAULT_LANGUAGE));
  assert.ok(languages.includes(FALLBACK_LANGUAGE));
  assert.deepEqual((await readdir(root)).sort(), languages);
  const files = NAMESPACES.map((name) => name + ".json").sort();
  const baseline = await Promise.all(NAMESPACES.map((name) => namespaceKeys(FALLBACK_LANGUAGE, name)));
  const all = baseline.flat();
  const unique = new Set(all);
  assert.equal(unique.size, all.length, "A translation key occurs in more than one namespace");
  for (const key of unique) {
    const parts = key.split(".");
    while (parts.length > 1) {
      parts.pop();
      assert.ok(!unique.has(parts.join(".")), "Translation is both a value and a parent of " + key);
    }
  }
  for (const language of languages) {
    assert.deepEqual((await readdir(new URL(language + "/", root))).sort(), files, language);
    for (const [index, namespace] of NAMESPACES.entries())
      assert.deepEqual(await namespaceKeys(language, namespace), baseline[index], language + "/" + namespace);
  }
});
