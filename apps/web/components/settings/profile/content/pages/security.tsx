/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { observer } from "mobx-react";
import { AccountPasswordForm } from "@plane/blocks/auth/account";
import { setToast } from "@plane/blocks/toast";
import { useTranslation } from "@plane/i18n";
import { ProfileSettingsHeading } from "@/components/settings/profile/heading";
import { authErrorHandler, type EAuthenticationErrorCodes } from "@/helpers/authentication.helper";
import { useUser } from "@/hooks/store/user";
import { AuthService } from "@/services/auth.service";

const auth = new AuthService();

export const SecurityProfileSettings = observer(function SecurityProfileSettings() {
  const { data: user, changePassword } = useUser();
  const { t } = useTranslation();

  async function submit(password: string, current?: string) {
    try {
      const { csrf_token } = await auth.requestCSRFToken();
      if (!csrf_token) throw new Error();
      await changePassword(csrf_token, {
        new_password: password,
        ...(current !== undefined && { old_password: current }),
      });
    } catch (reason) {
      const code = (reason as { error_code?: number | string } | undefined)?.error_code;
      const info = code ? authErrorHandler(String(code) as EAuthenticationErrorCodes) : undefined;
      const message =
        typeof info?.message === "string"
          ? info.message
          : t("auth.common.password.toast.change_password.error.message");
      setToast({
        type: "error",
        title: info?.title ?? t("auth.common.password.toast.change_password.error.title"),
        message,
      });
      throw new Error(message);
    }
    setToast({
      type: "success",
      title: t("auth.common.password.toast.change_password.success.title"),
      message: t("auth.common.password.toast.change_password.success.message"),
    });
  }

  return (
    <div className="size-full">
      <ProfileSettingsHeading title={t("auth.common.password.change_password.label.default")} />
      <div className="mt-7">
        <AccountPasswordForm mode="change" currentRequired={!user?.is_password_autoset} submit={submit} />
      </div>
    </div>
  );
});
