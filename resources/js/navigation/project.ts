/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

export interface Logo {
  in_use?: string;
  emoji?: { value?: string };
  icon?: { name?: string; color?: string };
}
export interface NavProject {
  id: string;
  identifier: string;
  name: string;
  member_role: number | null;
  archived_at?: string | null;
  logo_props?: Logo;
  cycle_view?: boolean;
  module_view?: boolean;
  issue_views_view?: boolean;
  page_view?: boolean;
  inbox_view?: boolean;
  intake_view?: boolean;
}
export interface NavLink {
  key: string;
  icon: string;
  path: string;
}
export function projectTabs(project: NavProject | undefined): NavLink[] {
  if (!project?.member_role) return [];
  const member = project.member_role >= 15;
  return [
    { path: "issues", key: "sidebar.work_items", icon: "WorkItems", show: true },
    { path: "cycles", key: "sidebar.cycles", icon: "Cycles", show: member && project.cycle_view },
    { path: "modules", key: "sidebar.modules", icon: "Module", show: member && project.module_view },
    { path: "views", key: "sidebar.views", icon: "Views", show: project.issue_views_view },
    { path: "pages", key: "sidebar.pages", icon: "Pages", show: project.page_view },
    { path: "intake", key: "sidebar.intake", icon: "Intake", show: project.intake_view ?? project.inbox_view },
  ].filter((tab) => tab.show);
}
export function projectEmoji(logo?: Logo | null): string {
  if (logo?.in_use !== "emoji" || !logo.emoji?.value) return "";
  const points = logo.emoji.value.split("-").map(Number);
  return points.every((n) => Number.isInteger(n) && n > 31 && n <= 0x10ffff && !(n >= 0xd800 && n <= 0xdfff))
    ? String.fromCodePoint(...points) : "";
}


// Propel chooses the user's avatar tint from the display name.
export function avatarColor(name: string): string {
  const colors = ["orange", "indigo", "emerald", "crimson", "pink", "purple"];
  let hash = 0;
  for (let i = 0; i < name.length; i++) hash = (hash * 31 + name.charCodeAt(i)) | 0;
  return colors[Math.abs(hash) % colors.length];
}
