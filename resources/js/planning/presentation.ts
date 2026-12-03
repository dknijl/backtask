/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

export type Kind = "cycles" | "modules";
export interface Group {
  id: string;
  name: string;
  description: string;
  start_date: string | null;
  target_date?: string | null;
  end_date?: string | null;
  status: string;
  owned_by_id?: string|null;
  lead_id?: string|null;
  member_ids?: string[];
  assignee_ids?: string[];
  backlog_issues: number;
  unstarted_issues: number;
  started_issues: number;
  cancelled_issues: number;
  completed_issues: number;
  total_issues: number;
}
export const moduleStatuses = ["backlog", "planned", "in-progress", "paused", "completed", "cancelled"];
export function groupStatus(kind: Kind, status: string) {
  if (kind === "modules") return "project_modules.status." + status.replace("-", "_");
  const stages: Record<string, string> = {
    DRAFT: "draft",
    CURRENT: "in_progress",
    UPCOMING: "yet_to_start",
    COMPLETED: "completed",
  };
  return "project_cycles.status." + (stages[status] ?? "draft");
}
export function canArchiveGroup(kind: Kind, row: Group) {
  return kind === "cycles"
    ? Boolean(row.end_date && new Date(row.end_date).getTime() <= Date.now())
    : ["completed", "cancelled"].includes(row.status);
}
