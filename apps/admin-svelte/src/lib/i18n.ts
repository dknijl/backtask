/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { createTranslationClient } from "@plane/i18n/client";

const { instance, ready } = createTranslationClient(["common", "admin", "auth", "workspace", "accessibility"]);
export { ready };
export const t = (key: string) => instance.t(key);
