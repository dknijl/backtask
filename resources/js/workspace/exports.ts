/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

export type ExportFormat = "csv" | "json" | "xlsx";

export interface ExportProject {
  id: string;
  name: string;
  member_role: number | null;
  archived_at?: string | null;
}

export function exportProjects(projects: ExportProject[]): ExportProject[] {
  return projects.filter((project) => !project.archived_at && [5, 15, 20].includes(project.member_role ?? 0));
}

export function exportRequest(provider: ExportFormat, all: boolean, selected: string[], multiple: boolean) {
  if (!all && !selected.length) return null;
  return { provider, project: all ? [] : selected, multiple };
}

/** Laravel can return a UTC database timestamp without an explicit timezone. */
export function exportDate(value: string): Date | undefined {
  const utc = /^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d(?:\.\d+)?$/u.test(value) ? value.replace(" ", "T") + "Z" : value;
  const date = new Date(utc);
  return Number.isNaN(date.valueOf()) ? undefined : date;
}
