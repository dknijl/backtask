/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { useMatch, useSearchParams } from "react-router";
import { PasswordRecoveryForm } from "@plane/blocks/auth/recovery";
import { AuthService } from "@plane/services";

const auth = new AuthService();

export default function SpacePasswordRecoveryPage() {
  const reset = useMatch("/accounts/reset-password");
  const [query] = useSearchParams();
  return (
    <main className="grid min-h-dvh place-items-center bg-surface-1 px-6 py-10 text-primary">
      <PasswordRecoveryForm
        mode={reset ? "reset" : "forgot"}
        surface="space"
        query={query}
        requestCsrf={() => auth.requestCSRFToken()}
        requestEmail={(email) => auth.sendResetPasswordLink({ email }, "space")}
      />
    </main>
  );
}
