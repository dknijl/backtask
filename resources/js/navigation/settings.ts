/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import type { NavLink } from "./project";

export const profileSettings: NavLink[] = [
  { path: "general", key: "profile.actions.profile", icon: "User" },
  { path: "preferences", key: "profile.actions.preferences", icon: "Preferences" },
  { path: "notifications", key: "profile.actions.notifications", icon: "Inbox" },
  { path: "security", key: "profile.actions.security", icon: "Lock" },
  { path: "api-tokens", key: "profile.actions.api-tokens", icon: "Settings" },
];

export const workspaceSettings: NavLink[] = [
  { path: "", key: "workspace_settings.settings.general.title", icon: "Settings" },
  { path: "members", key: "workspace_settings.settings.members.title", icon: "Members" },
  { path: "projects", key: "projects", icon: "Projects" },
  { path: "billing", key: "workspace_settings.settings.billing_and_plans.title", icon: "Workspace" },
  { path: "exports", key: "workspace_settings.settings.exports.title", icon: "Pages" },
  { path: "webhooks", key: "workspace_settings.settings.webhooks.title", icon: "Webhooks" },
];

export const projectSettings: NavLink[] = [
  { path: "", key: "common.general", icon: "Settings" },
  { path: "members", key: "common.members", icon: "Members" },
  { path: "features/cycles", key: "sidebar.cycles", icon: "Cycles" },
  { path: "features/modules", key: "sidebar.modules", icon: "Module" },
  { path: "features/views", key: "sidebar.views", icon: "Views" },
  { path: "features/pages", key: "sidebar.pages", icon: "Pages" },
  { path: "features/intake", key: "sidebar.intake", icon: "Intake" },
  { path: "states", key: "common.states", icon: "WorkItems" },
  { path: "labels", key: "common.labels", icon: "Labels" },
  { path: "estimates", key: "common.estimates", icon: "Estimate" },
  { path: "automations", key: "project_settings.automations.label", icon: "Automations" },
];
