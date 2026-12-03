/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { observer } from "mobx-react";
import {
  Dialog,
  DialogBody,
  DialogContent,
  DialogDescription,
  DialogHeader,
  DialogHeading,
  DialogMain,
  DialogTitle,
} from "@makeplane/propel/components/dialog";
import { AccountEmailForm } from "@plane/blocks/auth/account";
import { setToast } from "@plane/blocks/toast";
import { useTranslation } from "@plane/i18n";
import { authErrorHandler, type EAuthenticationErrorCodes } from "@/helpers/authentication.helper";
import { useUser } from "@/hooks/store/user";
import { AuthService } from "@/services/auth.service";
import userService from "@/services/user.service";

const auth = new AuthService();

export const ChangeEmailModal = observer(function ChangeEmailModal({
  isOpen,
  onClose,
}: {
  isOpen: boolean;
  onClose: () => void;
}) {
  const { signOut } = useUser();
  const { t } = useTranslation();
  const label = (key: string) => t("account_settings.profile.change_email_modal." + key);

  async function requestCode(email: string) {
    let exists = false;
    try {
      const { csrf_token } = await auth.requestCSRFToken();
      if (!csrf_token) throw new Error();
      exists = (await userService.checkEmail(csrf_token, email)).existing === true;
      if (!exists) await userService.generateEmailCode({ email });
    } catch (reason) {
      const response = reason as { error_code?: number | string; error_message?: string; error?: string } | undefined;
      const info = response?.error_code
        ? authErrorHandler(String(response.error_code) as EAuthenticationErrorCodes)
        : undefined;
      throw new Error(
        typeof info?.message === "string"
          ? info.message
          : response?.error || response?.error_message || label("form.email.errors.validation_failed")
      );
    }
    if (exists) throw new Error(label("form.email.errors.exists"));
  }

  async function confirm(email: string, code: string) {
    try {
      await userService.verifyEmailCode({ email, code });
    } catch (reason) {
      const response = reason as { error?: string; message?: string } | undefined;
      throw new Error(response?.error || response?.message || label("form.code.errors.invalid"));
    }
    setToast({ type: "success", title: label("toasts.success_title"), message: label("toasts.success_message") });
    try {
      await signOut();
    } catch {
      setToast({
        type: "error",
        title: t("auth.sign_out.toast.error.title"),
        message: t("auth.sign_out.toast.error.message"),
      });
    }
    onClose();
  }

  return (
    <Dialog
      open={isOpen}
      onOpenChange={(open) => {
        if (!open) onClose();
      }}
    >
      <DialogContent size="md" id="change-email-dialog">
        <DialogMain>
          <DialogHeader>
            <DialogHeading>
              <DialogTitle>{label("title")}</DialogTitle>
              <DialogDescription>{label("description")}</DialogDescription>
            </DialogHeading>
          </DialogHeader>
          <DialogBody>
            {isOpen && <AccountEmailForm requestCode={requestCode} confirm={confirm} cancel={onClose} />}
          </DialogBody>
        </DialogMain>
      </DialogContent>
    </Dialog>
  );
});
