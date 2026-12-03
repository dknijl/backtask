/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { expect, it, vi } from "vitest";
import { AccountEmailForm, AccountPasswordForm } from "./account";

vi.mock("@plane/i18n", () => ({ useTranslation: () => ({ t: (key: string) => key }) }));

it("checks the current, new and confirmation passwords before saving and clears them on success", async () => {
  const save = vi.fn(async () => {});
  render(<AccountPasswordForm mode="change" currentRequired submit={save} />);
  const old = await screen.findByLabelText("auth.common.password.current_password.label");
  const next = screen.getByLabelText("auth.common.password.new_password.label");
  const confirm = screen.getByLabelText("auth.common.password.confirm_password.label");
  const submit = screen.getByRole("button", { name: "auth.common.password.change_password.label.default" });
  const set = (field: HTMLElement, value: string) => fireEvent.input(field, { target: { value } });
  set(old, "Old-password1!");
  set(next, "Old-password1!");
  set(confirm, "Old-password1!");
  await waitFor(() => expect(submit.hasAttribute("disabled")).toBe(true));
  set(next, "Changed-password2!");
  await waitFor(() => expect(confirm.getAttribute("aria-invalid")).toBe("true"));
  set(confirm, "Changed-password2!");
  await waitFor(() => expect(submit.hasAttribute("disabled")).toBe(false));
  fireEvent.submit(next.closest("form")!);
  await waitFor(() => expect(save).toHaveBeenCalledWith("Changed-password2!", "Old-password1!"));
  await waitFor(() => expect((next as HTMLInputElement).value).toBe(""));
});

it("sets an initial password without requiring an old password, and keeps errors accessible", async () => {
  const save = vi.fn(async () => {
    throw new Error("Please try again");
  });
  render(<AccountPasswordForm mode="set" currentRequired={false} email="member@example.test" submit={save} />);
  const next = await screen.findByLabelText("auth.common.password.label");
  expect(document.activeElement).toBe(next);
  expect(screen.queryByLabelText("auth.common.password.current_password.label")).toBeNull();
  fireEvent.input(next, { target: { value: "New-password1!" } });
  fireEvent.input(screen.getByLabelText("auth.common.password.confirm_password.label"), {
    target: { value: "New-password1!" },
  });
  fireEvent.submit(next.closest("form")!);
  expect((await screen.findByRole("alert")).textContent).toBe("Please try again");
  expect(save).toHaveBeenCalledWith("New-password1!", undefined);
});

it("keeps the new address bound to the code step and returns focus after a rejected code", async () => {
  const request = vi.fn(async () => {});
  const confirm = vi.fn(async () => {
    throw new Error("Invalid code");
  });
  const cancel = vi.fn();
  render(<AccountEmailForm requestCode={request} confirm={confirm} cancel={cancel} />);
  const email = await screen.findByLabelText("account_settings.profile.change_email_modal.form.email.label");
  fireEvent.input(email, { target: { value: "member@example.test" } });
  fireEvent.submit(email.closest("form")!);
  const code = await screen.findByLabelText("account_settings.profile.change_email_modal.form.code.label");
  expect(email.hasAttribute("readonly")).toBe(true);
  await waitFor(() => expect(document.activeElement).toBe(code));
  fireEvent.input(code, { target: { value: "012345" } });
  fireEvent.submit(code.closest("form")!);
  expect((await screen.findByRole("alert")).textContent).toBe("Invalid code");
  expect(confirm).toHaveBeenCalledWith("member@example.test", "012345");
  fireEvent.click(screen.getByText("account_settings.profile.change_email_modal.actions.cancel"));
  expect(cancel).toHaveBeenCalledOnce();
});
