/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { error, redirect } from "@sveltejs/kit";
import { base } from "$app/paths";
import { UserService } from "@plane/services";
import { t } from "$lib/i18n";
import type { LayoutLoad } from "./$types";

export const load: LayoutLoad = async ({ parent }) => {
  await parent();
  const admin = await new UserService()
    .adminDetails({ allowSignedOut: true })
    .catch(() => error(503, t("instance_settings.load_error")));
  if (!admin) redirect(307, base + "/");
  if (!admin.email) error(503, t("instance_settings.load_error"));
  return { adminEmail: admin.email };
};
