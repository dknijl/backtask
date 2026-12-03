/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
export const webhookEvents = {project:"projects",issue:"sidebar.work_items",module:"modules",cycle:"cycles",issue_comment:"comments"} as const;
export type EventName = keyof typeof webhookEvents;
export type WebhookInput = {url:string;is_active:boolean} & Record<EventName,boolean>;
export type Webhook = WebhookInput & {id:string;created_at:string};
