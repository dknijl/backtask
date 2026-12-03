/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { observer } from "mobx-react";
import { AccountPasswordForm } from "@plane/blocks/auth/account";
import { setToast } from "@plane/blocks/toast";
import { useTranslation } from "@plane/i18n";
import { useUser } from "@/hooks/store/user";
import { useAppRouter } from "@/hooks/use-app-router";
import { AuthService } from "@/services/auth.service";
import { FormContainer } from "./common/container";
import { AuthFormHeader } from "./common/header";

const auth = new AuthService();

export const SetPasswordForm = observer(function SetPasswordForm() {
  const { t } = useTranslation();
  const { data: user, handleSetPassword } = useUser();
  const router = useAppRouter();

  async function submit(password: string) {
    try {
      const { csrf_token } = await auth.requestCSRFToken();
      if (!csrf_token || !user?.is_password_autoset) throw new Error();
      await handleSetPassword(csrf_token, { password });
      router.push("/");
    } catch (reason) {
      const message = (reason as { error?: string } | undefined)?.error ?? t("common.errors.default.message");
      setToast({ type: "error", title: t("common.errors.default.title"), message });
      throw new Error(message);
    }
  }

  return (
    <FormContainer>
      <AuthFormHeader title={t("auth.set_password.title")} description={t("auth.set_password.description")} />
      <AccountPasswordForm mode="set" email={user?.email} currentRequired={false} submit={submit} />
    </FormContainer>
  );
});
