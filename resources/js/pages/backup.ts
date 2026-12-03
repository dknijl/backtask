/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
import {getCsrfToken} from "../auth/client.ts";
export class DocumentUnavailable extends Error {}
export async function pageBackup(path:string,body:{initialize:true}|{description_binary:string}):Promise<{description_binary?:string}>{
 const response=await fetch(path,{method:"PATCH",credentials:"same-origin",cache:"no-store",
  headers:{"Accept":"application/json","Content-Type":"application/json","X-CSRF-TOKEN":await getCsrfToken("web")},body:JSON.stringify(body)});
 if([400,401,403,404,409,422].includes(response.status))throw new DocumentUnavailable();
 if(!response.ok)throw new Error("Page backup failed");
 return response.json();
}
export function binaryBase64(bytes:Uint8Array){
 const size=32768,chars:string[]=[];
 for(let i=0;i<bytes.length;i+=size)chars.push(String.fromCharCode(...bytes.subarray(i,i+size)));
 return btoa(chars.join(""));
}
