/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import type { NavLink, NavProject } from "./project";
import { projectTabs } from "./project.ts";
export type NavMode = "ACCORDION" | "TABBED";
export type SidebarItems = Record<string, { is_pinned: boolean; sort_order: number }>;
export type TabPreferences = { default_tab?: string; hide_in_more_menu?: string[] };
export function sidebarWidth(value: unknown) {
  const n = Number(value);
  return Number.isFinite(n) && value !== null && value !== "" ? Math.max(236, Math.min(350, Math.round(n))) : 250;
}
export function resizeKey(key: string, current: number) {
  const delta: Record<string, number> = { ArrowLeft: current - 10, ArrowRight: current + 10, Home: 236, End: 350 };
  return key in delta ? sidebarWidth(delta[key]) : undefined;
}
export function tabKey(path: string) {
  return path === "issues" ? "work_items" : path;
}
export function defaultProjectPath(project: NavProject, prefs?: TabPreferences) {
  return projectTabs(project).find((tab) => tabKey(tab.path) === prefs?.default_tab)?.path ?? "issues";
}
export function sortedLinks<T extends NavLink & { pref: string }>(links: T[], items: SidebarItems) {
  return links.toSorted((a, b) => (items[a.pref]?.sort_order ?? 0) - (items[b.pref]?.sort_order ?? 0));
}
