/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
export type IssueState = { id: string; name: string; group: string; color?: string; default?: boolean };
export type IssueMember = { role: number; member: { id: string; display_name: string; email?: string } };
export type IssueLabel = { id: string; name: string; color?: string };
import type {Selection} from "../backtask/attributes";
export type WorkItem = Partial<Selection> & {
  id: string;
  project_id: string;
  project_identifier?: string;
  sequence_id: number;
  name: string;
  sort_order?:number;
  priority: string;
  state_id: string;
  description_html?: string;
  description_display_html?: string;
  description_editable?: boolean;
  start_date: string | null;
  target_date: string | null;
  assignee_ids?: string[];
  label_ids?: string[];
  cycle_id?: string | null;
  module_ids?: string[];
  created_at?: string;
  created_by?: string;
  parent_id?: string | null;
  updated_at?: string;
  archived_at?: string;
};
export type IssuePage = {
  results: WorkItem[];
  next_cursor: string;
  prev_cursor: string;
  next_page_results: boolean;
  prev_page_results: boolean;
  total_count?: number;
  total_results?: number;
  total_pages?: number;
};
export const priorities = ["urgent", "high", "medium", "low", "none"] as const;

export function issueListQuery(search: URLSearchParams): URLSearchParams {
  const query = new URLSearchParams({ per_page: "50" });
  const term = search.get("q") || search.get("issue_search");
  if (term) query.set("issue_search", term);
  for (const field of ["state", "priority", "cycle", "module", "labels", "cursor"])
    if (search.get(field)) query.set(field, search.get(field)!);
  const assignee = search.get("assignee") || search.get("assignees");
  if (assignee) query.set("assignees", assignee);
  return query;
}

export function issueListLocation(base: string, current: URLSearchParams, values: Record<string, string | null> = {}) {
  const query = new URLSearchParams(current);
  query.delete("issue");
  for (const [field, value] of Object.entries(values)) {
    if (value) query.set(field, value);
    else query.delete(field);
  }
  return base + (query.size ? "?" + query : "");
}

export function issueDate(value: string | null | undefined, locale: string): string {
  if (!value) return "—";
  const date = new Date(value.slice(0, 10) + "T00:00:00Z");
  return Number.isNaN(date.valueOf())
    ? value
    : new Intl.DateTimeFormat(locale || "ja", {
        year: "numeric",
        month: "short",
        day: "numeric",
        timeZone: "UTC",
      }).format(date);
}

export function assigneeNames(ids: string[], members: IssueMember[]): Array<string | null> {
  return ids.map((id) => {
    const member = members.find((row) => row.member.id === id)?.member;
    return member?.display_name || member?.email || null;
  });
}
