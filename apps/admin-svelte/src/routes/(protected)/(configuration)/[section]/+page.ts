/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { error } from "@sveltejs/kit";
import type { PageLoad } from "./$types";

export const load: PageLoad = ({ params }) => {
  const section = params.section;
  if (section !== "authentication" && section !== "ai" && section !== "image" && section !== "email") error(404);
  return { section } as const;
};
