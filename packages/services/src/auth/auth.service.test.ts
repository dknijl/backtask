/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { expect, it, vi } from "vitest";
import { AxiosHeaders } from "axios";
import { AuthService } from "./auth.service";

it.each([
  [undefined, "/auth/get-csrf-token/"],
  ["instance-admin" as const, "/api/instances/admins/csrf/"],
])("requests the CSRF token from its owning guard (%s)", async (guard, path) => {
  const auth = new AuthService();
  const get = vi.spyOn(auth, "get").mockResolvedValue({
    data: { csrf_token: "token" },
    status: 200,
    statusText: "OK",
    headers: {},
    config: { headers: new AxiosHeaders() },
  });
  await expect(auth.requestCSRFToken(guard)).resolves.toEqual({ csrf_token: "token" });
  expect(get).toHaveBeenCalledWith(path, { validateStatus: null });
});

it("uses the Space password recovery endpoint for published links", async () => {
  const auth = new AuthService();
  const post = vi.spyOn(auth, "post").mockResolvedValue({
    data: {},
    status: 200,
    statusText: "OK",
    headers: {},
    config: { headers: new AxiosHeaders() },
  });
  const email = { email: "member@example.test" };
  await auth.sendResetPasswordLink(email, "space");
  expect(post).toHaveBeenCalledWith("/auth/spaces/forgot-password/", email);
});
