/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import i18next, { type Module, type i18n } from "i18next";
import ICU from "i18next-icu";
import resourcesToBackend from "i18next-resources-to-backend";
import { DEFAULT_LANGUAGE, FALLBACK_LANGUAGE, LANGUAGE_STORAGE_KEY, SUPPORTED_LANGUAGES } from "../constants/language";
import { DEFAULT_NAMESPACE, type TNamespace } from "../constants/namespaces";

export interface TranslationClient {
  instance: i18n;
  ready: Promise<void>;
}

export function createTranslationClient(namespaces: readonly TNamespace[], plugin?: Module): TranslationClient {
  const instance = i18next.createInstance();
  instance.use(ICU);
  if (plugin) instance.use(plugin);
  instance.use(
    resourcesToBackend((language: string, namespace: string) => import(`../locales/${language}/${namespace}.json`))
  );
  const stored = typeof window !== "undefined" ? window.localStorage?.getItem(LANGUAGE_STORAGE_KEY) : null;
  const lng = SUPPORTED_LANGUAGES.find(({ value }) => value === stored)?.value ?? DEFAULT_LANGUAGE;
  instance.on("languageChanged", (language) => {
    if (typeof document !== "undefined") document.documentElement.lang = language;
  });
  const ready = instance
    .init({
      lng,
      fallbackLng: FALLBACK_LANGUAGE,
      supportedLngs: SUPPORTED_LANGUAGES.map(({ value }) => value),
      ns: [...namespaces],
      defaultNS: DEFAULT_NAMESPACE,
      fallbackNS: namespaces.filter((ns) => ns !== DEFAULT_NAMESPACE),
      partialBundledLanguages: true,
      keySeparator: ".",
      nsSeparator: false,
      interpolation: { escapeValue: false },
      returnNull: false,
      returnEmptyString: false,
      returnObjects: false,
      react: { useSuspense: false },
    })
    .then(() => instance.loadNamespaces([...namespaces]));
  return { instance, ready };
}
