/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import { AssetUpload } from "../assets/upload";

export function uploadSpaceCommentImage(
  anchor: string,
  file: File,
  commentId?: string
): Promise<{ id: string; url: string }> {
  return new AssetUpload(
    "/api/public/assets/v2/anchor/" + encodeURIComponent(anchor) + "/",
    {
      entity_type: "COMMENT_DESCRIPTION",
      entity_identifier: commentId ?? "",
    },
    file
  ).submit();
}
