/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { useSearchParams } from "next/navigation";
import { PasswordRecoveryForm } from "@plane/blocks/auth/recovery";
import { AuthService } from "@plane/services";
import { FormContainer } from "./common/container";

const auth = new AuthService();

export function ForgotPasswordForm() {
  return (
    <FormContainer>
      <PasswordRecoveryForm
        mode="forgot"
        surface="web"
        query={useSearchParams()}
        requestCsrf={() => auth.requestCSRFToken()}
        requestEmail={(email) => auth.sendResetPasswordLink({ email })}
      />
    </FormContainer>
  );
}
