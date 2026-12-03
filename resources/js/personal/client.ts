/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { apiRequest } from "../auth/client";
export const workspaceApi = (slug: string) =>
  "/api/workspaces/" + encodeURIComponent(slug) + "/";
export const get = <T>(path: string): Promise<T> => apiRequest("web", path);
export const write = <T>(
  path: string,
  method: string,
  data?: Record<string, unknown>,
): Promise<T> => apiRequest("web", path, method, data);
export interface Page<T> {
  results: T[];
  total_count: number;
  next_page_results: boolean;
  next_cursor: string;
}
export interface Project {
  id: string;
  name: string;
  identifier: string;
  member_role: number | null;
  archived_at?: string | null;
  cycle_view?: boolean;
  module_view?: boolean;
}
export const paragraph = (text: string) =>
  text
    .split("\n")
    .map(
      (line) =>
        "<p>" +
        line
          .replaceAll("&", "&amp;")
          .replaceAll("<", "&lt;")
          .replaceAll(">", "&gt;") +
        "</p>",
    )
    .join("");
