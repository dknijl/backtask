/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { error } from "@sveltejs/kit";
import { InstanceService } from "@plane/services";
import { loadGeneralSettings } from "$lib/general";
import { t } from "$lib/i18n";
import type { PageLoad } from "./$types";

export const load: PageLoad = async ({ parent }) => {
  await parent();
  const settings = await loadGeneralSettings(new InstanceService()).catch(() =>
    error(503, t("instance_settings.load_error"))
  );
  return { settings };
};
