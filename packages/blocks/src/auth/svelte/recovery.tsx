/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { API_BASE_URL, EAuthErrorCodes, SITES_URL, WEB_URL } from "@plane/constants";
import { useTranslation, type TTranslationStore } from "@plane/i18n";
import { authErrorHandler } from "@plane/utils";
import { SvelteFormHost } from "./host";
import RecoveryForm from "./RecoveryForm.svelte";

export type RecoveryPageProps = {
  mode: "forgot" | "reset";
  surface: "web" | "space";
  query: URLSearchParams;
  requestCsrf: () => Promise<{ csrf_token: string }>;
  requestEmail: (email: string) => Promise<unknown>;
};

export type RecoveryOptions = Pick<RecoveryPageProps, "mode" | "requestCsrf" | "requestEmail"> & {
  t: TTranslationStore["t"];
  email: string;
  home: string;
  action?: string;
  error?: string;
};

export function PasswordRecoveryForm({ mode, surface, query, requestCsrf, requestEmail }: RecoveryPageProps) {
  const { t } = useTranslation();
  const email = query.get("email") ?? "";
  const home = (surface === "space" ? SITES_URL : WEB_URL).replace(/\/$/, "") + "/";
  const id = query.get("uidb64") ?? "";
  const token = query.get("token") ?? "";
  const hasToken = /^[A-Za-z0-9_-]{1,128}$/.test(id) && /^[A-Za-z0-9_-]{1,256}$/.test(token);
  const prefix = surface === "space" ? "/auth/spaces/" : "/auth/";
  const action = hasToken ? API_BASE_URL + prefix + "reset-password/" + id + "/" + token + "/" : undefined;
  const code = query.get("error_code") || (mode === "reset" && !action ? EAuthErrorCodes.INVALID_PASSWORD_TOKEN : null);
  const message = code ? authErrorHandler(code as EAuthErrorCodes)?.message : undefined;
  const error = typeof message === "string" ? message : undefined;
  return (
    <SvelteFormHost
      key={mode + query.toString()}
      component={RecoveryForm}
      options={{ mode, email, home, action, error, requestCsrf, requestEmail, t }}
    />
  );
}
