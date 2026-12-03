/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

export const ssr = false;
export const trailingSlash = "ignore";

import { ready } from "$lib/i18n";
export const load = async () => {
  await ready;
};
