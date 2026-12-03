/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

type Surface = "workspace" | "project";
type Invitation = { id: string; slug: string; project: string; token: string };
const uuid = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

export function readInvitation(surface: Surface): Invitation | null {
  if (typeof window === "undefined") return null;
  const url = new URL(window.location.href);
  const id = url.searchParams.get("invitation_id") ?? "";
  const slug = url.searchParams.get("slug") ?? "";
  const project = url.searchParams.get("project_id") ?? "";
  if (!uuid.test(id) || !/^[\p{L}\p{N}_-]+$/u.test(slug) || (surface === "project" && !uuid.test(project))) return null;
  let token = new URLSearchParams(url.hash.slice(1)).get("token") || url.searchParams.get("token");
  if (!token) {
    try {
      token = sessionStorage.getItem(`plane:${surface}-invitation:${id}`);
    } catch {
      return null;
    }
  }
  return token ? { id, slug, project, token } : null;
}

export function invitationForSignup(next: string | null) {
  if (!next?.startsWith("/workspace-invitations/")) return null;
  const url = new URL(next, window.location.href);
  if (url.pathname !== "/workspace-invitations/") return null;
  const id = url.searchParams.get("invitation_id") ?? "";
  if (!uuid.test(id)) return null;
  try {
    const token = sessionStorage.getItem(`plane:workspace-invitation:${id}`);
    return token ? { id, token } : null;
  } catch {
    return null;
  }
}

export function loginForInvitation(surface: Surface, invitation: Invitation) {
  // The proof stays in this tab, outside the sign-in URL and HTTP access logs.
  try {
    sessionStorage.setItem(`plane:${surface}-invitation:${invitation.id}`, invitation.token);
  } catch {
    // With storage disabled, the original mail can be reopened after sign-in.
  }
  const params = new URLSearchParams({ invitation_id: invitation.id, slug: invitation.slug });
  if (surface === "project") params.set("project_id", invitation.project);
  const next = `/${surface}-invitations/?${params}`;
  window.location.assign(`/?${new URLSearchParams({ next_path: next })}`);
}

export function forgetInvitation(surface: Surface, id: string) {
  try {
    sessionStorage.removeItem(`plane:${surface}-invitation:${id}`);
  } catch {
    /* storage can be disabled */
  }
}
