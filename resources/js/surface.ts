/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { createContext, mount, type Component } from "svelte";
import { createSubscriber } from "svelte/reactivity";
import { createTranslationClient } from "./i18n/client";
import SurfaceHost from "./SurfaceHost.svelte";
import type { Account } from "./auth/client";
// eslint-disable-next-line import/no-unassigned-import -- Vite emits this shared stylesheet in each surface manifest entry.
import "../css/surface.css";
import "../css/profile-theme.css";
import { applyStoredTheme, rememberTheme } from "./auth/theme";

export interface Boot {
  archive?: {project:string;name:string;identifier:string;date:string;mayRestore:boolean;number:number;more:boolean;
    items:{id:string;sequence_id:number;name:string;state:string}[];
    issue:{id:string;sequence_id:number;name:string;state:string;target_date:string|null;description_stripped:string|null}|null};
  screen: string;
  mayCreateProject?: boolean;
  errorReference?: string;
  backtask?:boolean;
  backtaskLayout?:"kanban"|"gantt";
  wikiId?:string;
  projectDisplay?:{accent:string|null;wiki_tree:boolean;wiki_images:boolean;parent_issues:boolean;gantt:boolean;shared_files:boolean};
  anchor?: string;
  settings?: { is_comments_enabled?: boolean; is_reactions_enabled?: boolean; is_votes_enabled?: boolean };
  project?: { identifier: string; name: string; description?: string };
  items?: Array<{ id: string; name: string; sequence_id: number; state_id: string; priority: string }>;
  locale?: string;
  guard?: "web" | "space";
  spacePath?: string;
  adminPath?: string;
  section?: string;
  workspaceSlug?: string;
  workspaceRole?: number;
  projectRole?: number;
  profileUserId?: string;
  projectId?: string;
  pageId?: string;
  groupId?: string;
  socketPath?: string;
  projectIdentifier?: string;
  projectName?:string;
  mayWrite?: boolean;
  mayDelete?: boolean;
  issueDisplay?:{filters:Record<string,unknown>;properties:Record<string,boolean>};
  issueListPanelEnabled?: boolean;
  selectedIssueId?: string;
  selectedMayWrite?: boolean;
  selectedMayDelete?: boolean;
  mayArchive?: boolean;
  issueId?: string;
  viewId?: string;
  provider?: string | null;
  user?: Account | null;
}

export const [getUpdateSurface, setUpdateSurface] = createContext<(changes: Partial<Pick<Boot, "projectDisplay" | "backtask">>) => void>();
const translations = createTranslationClient();
const trackLanguage = createSubscriber(update => {
  translations.instance.on("languageChanged", update);
  return () => translations.instance.off("languageChanged", update);
});
export async function changeLanguage(language: string) {
  await translations.instance.changeLanguage(language);
  localStorage.setItem("userLanguage", language);
}
export const t = (key: string, values?: Record<string, unknown>) => {
  trackLanguage();
  return translations.instance.t(key, values);
};

export async function startSurface(component: Component<{ boot: Boot }>) {
  const target = document.getElementById("plane-app");
  const encoded = document.getElementById("plane-boot")?.textContent;
  if (!target || !encoded) throw new Error("The page is missing the Backtask application boot data.");
  const boot: Boot = JSON.parse(encoded);
  const system = matchMedia("(prefers-color-scheme: dark)");
  applyStoredTheme();
  system.addEventListener("change", applyStoredTheme);
  window.addEventListener("storage", applyStoredTheme);
  if (boot.user && !boot.adminPath && !boot.spacePath) {
    void fetch("/api/users/me/profile/", {credentials:"same-origin",cache:"no-store"})
      .then(response=>response.ok ? response.json() : null).then(profile=>{if(profile?.theme?.theme)rememberTheme(profile.theme)}).catch(()=>{});
  }
  await translations.ready;
  if (!localStorage.getItem("userLanguage") && boot.locale) {
    await translations.instance.changeLanguage(boot.locale);
  }
  mount(SurfaceHost, { target, props: { initial: boot, Page: component } });
}
