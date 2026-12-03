/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { apiRequest } from "../auth/client.ts";

type UploadIntent = {
  asset_id: string;
  upload_data: { url: string; fields: Record<string, string> };
};

export type AssetTarget =
  | { entity_type: "ISSUE_ATTACHMENT" | "PROJECT_COVER" | "PAGE_DESCRIPTION" | "COMMENT_DESCRIPTION"; entity_identifier: string }
  | { entity_type: "ISSUE_ATTACHMENT"; entity_identifier?: null }
  | { entity_type: "WORKSPACE_LOGO" | "USER_AVATAR" | "USER_COVER" };

export class AssetUpload {
  private intent?: UploadIntent;
  private transferred = false;

  private readonly path: string;
  private readonly target: AssetTarget;
  private readonly file: File;

  constructor(path: string, target: AssetTarget, file: File) {
    this.path = path;
    this.target = target;
    this.file = file;
  }

  async discardUnbound() {
    if(this.intent) await apiRequest("web", this.path+encodeURIComponent(this.intent.asset_id)+"/?unbound=1", "DELETE");
  }

  async submit(request = fetch) {
    this.intent ??= (await apiRequest(
      "web",
      this.path,
      "POST",
      {
        ...this.target,
        name: this.file.name,
        size: this.file.size,
        type: this.file.type || "application/octet-stream",
      },
      request
    )) as UploadIntent;
    if (!this.transferred) {
      const form = new FormData();
      for (const [name, value] of Object.entries(this.intent.upload_data.fields)) form.set(name, value);
      form.set("file", this.file);
      const response = await request(this.intent.upload_data.url, { method: "POST", body: form, credentials: "omit" });
      if (!response.ok) {
        if (response.status === 403) this.intent = undefined;
        throw new Error("Upload failed (" + response.status + ")");
      }
      this.transferred = true;
    }
    const url = this.path + encodeURIComponent(this.intent.asset_id) + "/";
    await apiRequest("web", url, "PATCH", {}, request);
    return {id:this.intent.asset_id,url};
  }
}
