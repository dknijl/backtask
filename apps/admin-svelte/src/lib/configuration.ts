/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { InstanceService } from "@plane/services";
import type { IFormattedInstanceConfiguration, TInstanceConfigurationKeys } from "@plane/types";

export type Values = Partial<IFormattedInstanceConfiguration>;
export type Field = {
  key: TInstanceConfigurationKeys;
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

export async function saveConfiguration(changes: Values) {
  const result = await new InstanceService().updateConfigurations(changes);
  const saved: Values = Object.fromEntries(result.map(({ key, value }) => [key, value]));
  if (!Object.keys(changes).every((key) => Object.hasOwn(saved, key)))
    throw new Error("Incomplete configuration update");
  return saved;
}
