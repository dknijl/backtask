/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { SvelteFormHost } from "@plane/blocks/auth/svelte-host";
import { API_BASE_URL } from "@plane/constants";
import { useTranslation } from "@plane/i18n";
import Invitation from "./Invitation.svelte";

export default function ProjectInvitationPage() {
  const { t } = useTranslation();
  return (
    <SvelteFormHost
      component={Invitation}
      options={{
        api: API_BASE_URL,
        labels: {
          title: t("invitations"),
          accept: t("accept_and_join"),
          decline: t("decline"),
          home: t("go_home"),
          inactive: t("no_pending_invites"),
          error: t("something_went_wrong_please_try_again"),
          loading: t("loading"),
          login: t("auth.common.login"),
        },
      }}
    />
  );
}
