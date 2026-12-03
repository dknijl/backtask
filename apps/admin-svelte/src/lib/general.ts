/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import type { IInstance, IInstanceAdmin } from "@plane/types";

type InstanceDetails = Pick<IInstance, "instance_id" | "instance_name">;
type AdminContact = Pick<IInstanceAdmin, "user_detail">;

export interface GeneralSettings {
  instance: InstanceDetails;
  contactEmail: string;
}

export async function loadGeneralSettings(instances: {
  info(): Promise<{ instance: InstanceDetails }>;
  admins(): Promise<AdminContact[]>;
}): Promise<GeneralSettings> {
  const [{ instance }, admins] = await Promise.all([instances.info(), instances.admins()]);
  // The shared read clients also return Django's response body for non-2xx responses.
  if (!instance?.instance_id || !Array.isArray(admins)) {
    throw new Error("Could not load instance settings");
  }
  return { instance, contactEmail: admins[0]?.user_detail?.email ?? "" };
}
