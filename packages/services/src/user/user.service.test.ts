/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { expect, it, vi } from "vitest";
import { UserService } from "./user.service";

it.each([401, 403])("allows a signed-out result only when requested for HTTP %i", async (status) => {
  const users = new UserService();
  const data = { detail: "Access denied" };
  vi.spyOn(users, "get").mockRejectedValue({ response: { status, data } });
  await expect(users.adminDetails()).rejects.toEqual(data);
  await expect(users.adminDetails({ allowSignedOut: true })).resolves.toBeNull();
});

it("preserves a service failure during an optional session check", async () => {
  const users = new UserService();
  const data = { detail: "Unavailable" };
  vi.spyOn(users, "get").mockRejectedValue({ response: { status: 503, data } });
  await expect(users.adminDetails({ allowSignedOut: true })).rejects.toEqual(data);
});
