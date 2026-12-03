/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

export type Guard = "web" | "admin" | "space";

export interface Account {
  id: string;
  email: string;
  display_name?: string;
  first_name?: string;
  last_name?: string;
  user_timezone?: string;
  is_password_autoset?: boolean;
  avatar_url?: string | null;
  cover_image_url?: string | null;
}

type AdminScreen = { screen: "setup" | "sign-in" } | { screen: "profile"; user: Account };

async function readJson(path: string, request: typeof fetch) {
  const response = await request(path, {
    cache: "no-store",
    credentials: "same-origin",
    headers: { Accept: "application/json" },
  });
  if (!response.ok) throw new Error("The server could not load " + path);
  return response.json();
}

export async function getCsrfToken(guard: Guard, request = fetch): Promise<string> {
  const path = guard === "admin" ? "/api/instances/admins/csrf/" : "/auth/get-csrf-token/";
  const result = await readJson(path, request);
  if (typeof result?.csrf_token !== "string" || !result.csrf_token) throw new Error("Missing CSRF token");
  return result.csrf_token;
}

export async function loadAdminScreen(request = fetch): Promise<AdminScreen> {
  const { instance } = await readJson("/api/instances/", request);
  if (instance?.is_setup_done === false) return { screen: "setup" };
  if (instance?.is_setup_done !== true) throw new Error("Missing instance status");
  const session = await readJson("/api/instances/admins/session/", request);
  if (session?.is_authenticated === false) return { screen: "sign-in" };
  if (
    session?.is_authenticated !== true ||
    typeof session.user?.email !== "string" ||
    typeof session.user?.id !== "string"
  ) {
    throw new Error("Missing administrator identity");
  }
  return { screen: "profile", user: session.user };
}

export class ApiValidationError extends Error {}
export class ApiStatusError extends Error {
  readonly status: number;
  constructor(status:number) {
    super("Request failed ("+status+")");
    this.status=status;
  }
}

export async function apiRequest(
  guard: Guard,
  path: string,
  method = "GET",
  data?: Record<string, unknown> | Array<Record<string, unknown>>,
  request = fetch
) {
  const headers: Record<string, string> = { Accept: "application/json" };
  if (method !== "GET") {
    headers["X-CSRF-TOKEN"] = await getCsrfToken(guard, request);
    headers["Content-Type"] = "application/json";
  }
  const response = await request(path, {
    method,
    headers,
    credentials: "same-origin",
    cache: "no-store",
    body: data ? JSON.stringify(data) : undefined,
  });
  if (!response.ok) {
    if (response.status === 400 || response.status === 422 || response.status === 409) {
      const body = await response.json().catch(() => null);
      for (const key of ["error", "detail", "name", "color", "group", "parent"]) {
        const reason = Array.isArray(body?.[key]) ? body[key][0] : body?.[key];
        if (typeof reason === "string") throw new ApiValidationError(reason);
      }
    }
    throw new ApiStatusError(response.status);
  }
  return response.status === 204 ? null : response.json();
}
