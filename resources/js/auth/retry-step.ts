/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
export function retryStep(code: string | null): { registration: boolean; magic: boolean; message: string } | undefined {
  if (!code) return;
  if (code === "5035" || code === "5065" || code === "5021")
    return {
      registration: code !== "5065",
      magic: false,
      message: code === "5021" ? "Please use a stronger password." : "Authentication failed. Please try again.",
    };
  const signup = ["5050", "5092", "5097", "5102"];
  if (signup.includes(code) || ["5080", "5090", "5095", "5100"].includes(code)) {
    const message =
      code === "5050" || code === "5080"
        ? "Invalid email. Please try again."
        : code === "5092" || code === "5090"
          ? "Invalid magic code. Please try again."
          : "Expired magic code. Please try again.";
    return { registration: signup.includes(code), magic: true, message };
  }
}

export function sessionErrorMessage(message: string | null, code: string | null, translate: (key: string) => string): string {
  if (message === "PASSWORD_TOO_WEAK") return translate("auth.sign_up.errors.password.strength");
  if (message === "INVALID_ADMIN_EMAIL" || message === "INVALID_EMAIL") return translate("auth.common.email.errors.invalid");
  return retryStep(code)?.message ?? translate("something_went_wrong_please_try_again");
}
