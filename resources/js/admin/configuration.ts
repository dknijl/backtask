/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { apiRequest } from "../auth/client.ts";

export type Values = Record<string, string>;
export type Field = {
  key: string;
  label: string;
  type?: "password" | "checkbox" | "email" | "number" | "url";
  required?: boolean;
};
export const providers = { google: "Google", github: "GitHub", gitlab: "GitLab", gitea: "Gitea" } as const;
export type Provider = keyof typeof providers;

export function providerFields(provider: Provider): Field[] {
  const prefix = provider.toUpperCase() as Uppercase<Provider>;
  const fields: Field[] = [
    { key: `${prefix}_CLIENT_ID`, label: "instance_settings.client_id", required: true },
    { key: `${prefix}_CLIENT_SECRET`, label: "instance_settings.secret", required: true, type: "password" },
    { key: `ENABLE_${prefix}_SYNC`, label: "instance_settings.sync", type: "checkbox" },
  ];
  if (provider === "gitlab" || provider === "gitea") {
    fields.unshift({
      key: provider === "gitlab" ? "GITLAB_HOST" : "GITEA_HOST",
      label: "instance_settings.host",
      required: true,
      type: "url",
    });
  }
  if (provider === "github") fields.push({ key: "GITHUB_ORGANIZATION_ID", label: "instance_settings.org_id" });
  return fields;
}

export const fieldsBySection = {
  ai: [
    { key: "LLM_MODEL", label: "instance_settings.model" },
    { key: "LLM_API_KEY", label: "instance_settings.api_key", type: "password" },
  ],
  image: [{ key: "UNSPLASH_ACCESS_KEY", label: "instance_settings.api_key", type: "password" }],
  email: [
    { key: "EMAIL_HOST", label: "instance_settings.host", required: true },
    { key: "EMAIL_PORT", label: "instance_settings.port", type: "number", required: true },
    { key: "EMAIL_FROM", label: "instance_settings.sender", type: "email", required: true },
    { key: "EMAIL_HOST_USER", label: "auth.common.username.label" },
    { key: "EMAIL_HOST_PASSWORD", label: "password", type: "password" },
  ],
} satisfies Record<string, Field[]>;

export const methodKeys = [
  "ENABLE_EMAIL_PASSWORD",
  "ENABLE_MAGIC_LINK_LOGIN",
  "IS_GOOGLE_ENABLED",
  "IS_GITHUB_ENABLED",
  "IS_GITLAB_ENABLED",
  "IS_GITEA_ENABLED",
] as const;

export function adminRequest(path: string, method = "GET", data?: Record<string, string>, request = fetch) {
  return apiRequest("admin", path, method, data, request);
}

function configurationValues(rows: unknown): Values {
  if (!Array.isArray(rows)) throw new Error("Missing configuration rows");
  for (const row of rows) {
    if (typeof row?.key !== "string" || (row.value !== null && typeof row.value !== "string")) {
      throw new Error("Invalid configuration value");
    }
  }
  return Object.fromEntries(rows.map(({ key, value }) => [key, value ?? ""]));
}

export async function loadConfiguration(): Promise<Values> {
  return configurationValues(await adminRequest("/api/instances/configurations/"));
}

export async function saveConfiguration(changes: Values, request = fetch): Promise<Values> {
  const rows = await adminRequest("/api/instances/configurations/", "PATCH", changes, request);
  const saved = configurationValues(rows);
  if (!Object.keys(changes).every((key) => Object.hasOwn(saved, key)))
    throw new Error("Incomplete configuration update");
  return saved;
}

export function providerDraft(provider: Provider, saved: Values): Values {
  const draft: Values = {};
  for (const field of providerFields(provider)) {
    draft[field.key] = field.type === "password" ? "" : saved[field.key] ?? (field.type === "checkbox" ? "0" : "");
  }
  return draft;
}

export function providerChanges(provider: Provider, saved: Values, draft: Values): Values {
  const baseline = providerDraft(provider, saved);
  return Object.fromEntries(Object.entries(draft).filter(([key, value]) => value !== baseline[key]));
}

export function providerConfigured(provider: Provider, saved: Values) {
  return providerFields(provider).every((field) => !field.required || !!saved[field.key]);
}

export function lastAuthMethod(key: string, values: Values) {
  return methodKeys.some((method) => method === key) && values[key] === "1" &&
    !methodKeys.some((method) => method !== key && values[method] === "1");
}
