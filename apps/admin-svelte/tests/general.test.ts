/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import assert from "node:assert/strict";
import test from "node:test";
import { loadGeneralSettings } from "../src/lib/general.ts";

test("a Django error body from the administrator list cannot produce an editable form", async () => {
  const instance = { instance_name: "Plane", instance_id: "test" };
  await assert.rejects(
    loadGeneralSettings({
      info: async () => ({ instance }),
      admins: () => Response.json({ detail: "Permission denied." }).json(),
    }),
    /Could not load instance settings/
  );
});

test("the general form uses the first administrator's contact and the current instance", async () => {
  const instance = { instance_name: "既存の設定", instance_id: "existing-id" };
  const contact = { user_detail: { email: "first@example.test" } };
  const info = async () => ({ instance });
  const { contactEmail, instance: loaded } = await loadGeneralSettings({
    info,
    admins: async () => Response.json([contact, { user_detail: { email: "second@example.test" } }]).json(),
  });
  assert.deepEqual(loaded, instance);
  assert.equal(contactEmail, contact.user_detail.email);
  assert.equal((await loadGeneralSettings({ info, admins: async () => [] })).contactEmail, "");
});
