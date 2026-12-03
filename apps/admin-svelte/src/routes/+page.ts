/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { error, redirect } from "@sveltejs/kit";
import { base } from "$app/paths";
import { AuthService, InstanceService, UserService } from "@plane/services";
import { t } from "$lib/i18n";
import type { PageLoad } from "./$types";

export const load: PageLoad = async ({ parent }) => {
  await parent();
  const fail = () => error(503, t("instance_settings.load_error"));
  const { instance } = await new InstanceService().info().catch(fail);
  if (typeof instance?.is_setup_done !== "boolean") fail();
  if (instance.is_setup_done) {
    const admin = await new UserService().adminDetails({ allowSignedOut: true }).catch(fail);
    if (admin?.id) redirect(307, base + "/general/");
  }
  const guard = instance.is_setup_done ? "instance-admin" : "web";
  const csrf = await new AuthService().requestCSRFToken(guard).catch(fail);
  if (!csrf?.csrf_token) fail();
  return { setup: !instance.is_setup_done, csrf: csrf.csrf_token };
};
