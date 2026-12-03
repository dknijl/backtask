/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { error } from "@sveltejs/kit";
import { InstanceWorkspaceService } from "@plane/services";
import { t } from "$lib/i18n";
import type { PageLoad } from "./$types";

export const load: PageLoad = async ({ parent }) => {
  await parent();
  const workspaces = await new InstanceWorkspaceService()
    .list()
    .catch(() => error(503, t("instance_settings.load_error")));
  return { workspaces };
};
