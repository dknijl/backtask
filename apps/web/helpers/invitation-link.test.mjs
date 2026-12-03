/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import assert from "node:assert/strict";
import test from "node:test";
import { readInvitation, loginForInvitation, forgetInvitation } from "./invitation-link.ts";

test("invitation sign-in preserves a fragment or legacy proof only in its tab", (t) => {
  const id = "11111111-1111-1111-1111-111111111111";
  const project = "22222222-2222-2222-2222-222222222222";
  const path = "/project-invitations/?invitation_id=" + id + "&project_id=" + project + "&slug=plane";
  const location = {
    href: "https://plane.example" + path,
    assign(next) {
      this.href = new URL(next, this.href).href;
    },
  };
  const secrets = new Map();
  Object.defineProperty(globalThis, "window", { configurable: true, value: { location } });
  Object.defineProperty(globalThis, "sessionStorage", {
    configurable: true,
    value: {
      setItem: (key, value) => secrets.set(key, value),
      getItem: (key) => secrets.get(key) ?? null,
      removeItem: (key) => secrets.delete(key),
    },
  });
  t.after(() => {
    delete globalThis.window;
    delete globalThis.sessionStorage;
  });
  for (const part of ["#token=example", "&token=example"]) {
    location.assign(path + part);
    loginForInvitation("project", readInvitation("project"));
    const signIn = new URL(location.href);
    const next = signIn.searchParams.get("next_path");
    assert.equal(signIn.pathname, "/");
    assert(!next.includes("token"));
    location.assign(next);
    assert.equal(readInvitation("project").token, "example");
    forgetInvitation("project", id);
    assert.equal(readInvitation("project"), null);
  }
});
