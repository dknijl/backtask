/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { isValidElement } from "react";
import { useTranslation } from "@plane/i18n";
import type { TOAuthOption } from "@plane/types";
import { SvelteFormHost } from "./host";
import MemberForm from "./MemberForm.svelte";
import Providers from "./Providers.svelte";

export type MemberFormOptions = {
  mode: "SIGN_IN" | "SIGN_UP";
  step: "EMAIL" | "PASSWORD" | "UNIQUE_CODE";
  surface: "web" | "space";
  email: string;
  nextPath?: string | null;
  smtp: boolean;
  magic: boolean;
  verifyEmail: (data: { email: string }) => Promise<void>;
  requestCsrf: () => Promise<{ csrf_token: string }>;
  requestCode: (email: string) => Promise<unknown>;
  showCode: () => void;
  editEmail: () => void;
};

export function MemberAuthForm(props: MemberFormOptions) {
  const { t } = useTranslation();
  return <SvelteFormHost key={props.step} component={MemberForm} options={{ ...props, t }} />;
}

export function MemberProviders({
  options,
  compact,
  showDivider,
}: {
  options: TOAuthOption[];
  compact: boolean;
  showDivider: boolean;
}) {
  const { t } = useTranslation();
  const providers = options
    .filter((item) => item.enabled !== false)
    .map(({ id, text, icon, onClick }) => ({
      id,
      text,
      onClick,
      logo: isValidElement<{ src: string }>(icon) && icon.type === "img" ? icon.props.src : undefined,
    }));
  return (
    <SvelteFormHost
      component={Providers}
      options={{ providers, compact, divider: showDivider ? t("common.or") : "" }}
    />
  );
}
