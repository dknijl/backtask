/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

export function projectIssueListLocation(current: URLSearchParams, field: "cursor" | "issue", value: string) {
  const next = new URLSearchParams(current);
  if (value) next.set(field, value);
  else next.delete(field);
  if (field === "cursor") next.delete("issue");
  return next;
}

export function projectIssueListFilters(current: URLSearchParams, form: FormData) {
  const next = new URLSearchParams(current);
  for (const field of ["q", "state", "assignee"]) {
    const value = form.get(field);
    if (typeof value === "string" && value.trim()) next.set(field, value.trim());
    else next.delete(field);
  }
  next.delete("cursor");
  next.delete("issue");
  return next;
}
