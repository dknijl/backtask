/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { initReactI18next } from "react-i18next";
import { createTranslationClient, type TranslationClient } from "./client";
import { NAMESPACES } from "../constants/namespaces";

export const { instance: i18nInstance, ready: initPromise }: TranslationClient = createTranslationClient(
  NAMESPACES,
  initReactI18next
);
