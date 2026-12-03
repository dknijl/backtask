/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { prosemirrorJSONToYXmlFragment } from "@tiptap/y-tiptap";
import { titleSchema } from "./schema.ts";
import * as Y from "yjs";

export function newPageSnapshot(title: string): string {
  const document = new Y.Doc();
  try {
    document.getXmlFragment("default").insert(0, [new Y.XmlElement("paragraph")]);
    prosemirrorJSONToYXmlFragment(
      titleSchema,
      { type: "doc", content: [{ type: "heading", attrs: { level: 1 }, content: [{ type: "text", text: title }] }] },
      document.getXmlFragment("title")
    );
    return btoa(String.fromCharCode(...Y.encodeStateAsUpdate(document)));
  } finally {
    document.destroy();
  }
}
