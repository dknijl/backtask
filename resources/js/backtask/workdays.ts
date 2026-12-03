/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
export type WorkingCalendar = {workdays:number[]; holidays:string[]};
const day = 86400000;
export function workingCount(start:string,end:string,calendar:WorkingCalendar): number {
  const first=Date.parse(start.slice(0,10)+"T00:00:00Z"), last=Date.parse(end.slice(0,10)+"T00:00:00Z");
  const length=1+(last-first)/day;
  if(!Number.isFinite(length)||length<1)return 0;
  const days=new Set(calendar.workdays);
  let count=Math.floor(length/7)*days.size;
  for(let index=0;index<length%7;index++)if(days.has(new Date(first+index*day).getUTCDay()))count++;
  for(const holiday of new Set(calendar.holidays)){
    const time=Date.parse(holiday+"T00:00:00Z");
    if(time>=first&&time<=last&&days.has(new Date(time).getUTCDay()))count--;
  }
  return count;
}
