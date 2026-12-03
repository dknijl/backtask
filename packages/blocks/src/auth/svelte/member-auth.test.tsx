/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { expect, it, vi } from "vitest";
import { MemberAuthForm, type MemberFormOptions } from "./member-auth";

vi.mock("@plane/i18n", () => ({ useTranslation: () => ({ t: (key: string) => key }) }));

const options: MemberFormOptions = {
  mode: "SIGN_IN",
  step: "PASSWORD",
  surface: "space",
  email: "member@example.test",
  nextPath: "/issues/example/?board=work",
  smtp: true,
  magic: true,
  verifyEmail: vi.fn(),
  requestCsrf: async () => ({ csrf_token: "test-token" }),
  requestCode: vi.fn(),
  showCode: vi.fn(),
  editEmail: vi.fn(),
};

it.each([
  ["web", "SIGN_UP", "UNIQUE_CODE", "/auth/magic-sign-up/"],
  ["space", "SIGN_IN", "PASSWORD", "/auth/spaces/sign-in/"],
] as const)("submits the %s form with its CSRF token and next path", async (surface, mode, step, action) => {
  const submit = vi.spyOn(HTMLFormElement.prototype, "submit").mockImplementation(() => {});
  try {
    render(<MemberAuthForm {...options} surface={surface} mode={mode} step={step} />);
    const input = await screen.findByLabelText(
      step === "PASSWORD" ? "auth.common.password.label" : "auth.common.unique_code.label"
    );
    fireEvent.input(input, { target: { value: step === "PASSWORD" ? "example" : "01234567" } });
    const form = input.closest("form")!;
    fireEvent.submit(form);
    await waitFor(() => expect(submit).toHaveBeenCalledOnce());
    expect(new URL(form.action).pathname).toBe(action);
    const data = new FormData(form);
    expect(data.get("csrfmiddlewaretoken")).toBe("test-token");
    expect(data.get("next_path")).toBe(options.nextPath);
    expect(data.get("email")).toBe(options.email);
    expect(data.get(step === "PASSWORD" ? "password" : "code")).toBe(step === "PASSWORD" ? "example" : "01234567");
  } finally {
    submit.mockRestore();
  }
});

it("keeps the credential form usable when fetching a CSRF token fails", async () => {
  render(
    <MemberAuthForm
      {...options}
      requestCsrf={async () => {
        throw new Error("offline");
      }}
    />
  );
  const input = await screen.findByLabelText("auth.common.password.label");
  fireEvent.submit(input.closest("form")!);
  expect((await screen.findByRole("alert")).textContent).toBe("something_went_wrong_please_try_again");
  expect(screen.getByRole("button", { name: "common.continue" }).hasAttribute("disabled")).toBe(false);
});
