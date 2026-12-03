/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

export const globalViews = ["all-issues", "assigned", "created", "subscribed"];
export function builtinTitle(key: string) {
  return "default_global_view." + (key === "all-issues" ? "all_issues" : key);
}
export function builtinFilter(key: string, actor: string) {
  const names: Record<string, string> = { assigned: "assignees", created: "created_by", subscribed: "subscriber" };
  if(key==="notified")return new URLSearchParams({notified:"true"});
  return new URLSearchParams(names[key] ? { [names[key]]: actor } : {});
}
