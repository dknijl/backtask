/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { error } from "@sveltejs/kit";
import { InstanceService } from "@plane/services";
import type { Values } from "$lib/configuration";
import { t } from "$lib/i18n";
import type { LayoutLoad } from "./$types";

export const load: LayoutLoad = async ({ parent }) => {
  await parent();
  const rows = await new InstanceService().configurations().catch(() => error(503, t("instance_settings.load_error")));
  if (!Array.isArray(rows)) error(503, t("instance_settings.load_error"));
  const config: Values = Object.fromEntries(rows.map(({ key, value }) => [key, value]));
  return { config };
};
