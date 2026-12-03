/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { error } from "@sveltejs/kit";
import { providers, type Provider } from "$lib/configuration";
import type { PageLoad } from "./$types";

export const load: PageLoad = ({ params }) => {
  if (!Object.hasOwn(providers, params.provider)) error(404);
  return { provider: params.provider as Provider };
};
