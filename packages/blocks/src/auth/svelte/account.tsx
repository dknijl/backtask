/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { useTranslation, type TTranslationStore } from "@plane/i18n";
import { SvelteFormHost } from "./host";
import Password from "./AccountPassword.svelte";
import Email from "./AccountEmail.svelte";

export type PasswordOptions = {
  mode: "set" | "change";
  currentRequired: boolean;
  email?: string;
  submit: (password: string, current?: string) => Promise<void>;
};
export type EmailOptions = {
  requestCode: (email: string) => Promise<void>;
  confirm: (email: string, code: string) => Promise<void>;
  cancel: () => void;
};
export type AccountLabels = { t: TTranslationStore["t"] };

export function AccountPasswordForm(options: PasswordOptions) {
  const { t } = useTranslation();
  return <SvelteFormHost component={Password} options={{ ...options, t }} />;
}

export function AccountEmailForm(options: EmailOptions) {
  const { t } = useTranslation();
  return <SvelteFormHost component={Email} options={{ ...options, t }} />;
}
