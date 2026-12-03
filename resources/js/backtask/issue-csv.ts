/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
export const csvFields = ["name", "state_id", "priority", "start_date", "target_date"] as const;
export type CsvField = typeof csvFields[number];
export type CsvRecord = Partial<Record<CsvField, string>>;
const aliases: Record<CsvField,string[]> = {
  name:["件名","課題名","タイトル","title"], state_id:["状態","status","state"], priority:["優先度"],
  start_date:["開始日","start"], target_date:["期限日","期限","due","due_date"]
};
export function guessField(header:string): CsvField | "" {
  const value=header.trim().toLowerCase();
  return csvFields.find(key=>key===value||aliases[key].includes(value)) ?? "";
}
export function parseCsv(source:string):string[][] {
  const text=source.replace(/^\uFEFF/u,"");
  const rows:string[][]=[];
  let row:string[]=[], value="", quoted=false, closed=false;
  function endRow(){
    row.push(value);
    if(row.some(cell=>cell.trim()!=="")) rows.push(row);
    row=[];value="";closed=false;
  }
  for(let i=0;i<text.length;i++){
    const ch=text[i];
    if(quoted){
      if(ch!=='"') value+=ch;
      else if(text[i+1]==='"'){value+='"';i++}
      else {quoted=false;closed=true}
    }else if(ch===","){row.push(value);value="";closed=false}
    else if(ch==="\n"||ch==="\r"){
      if(ch==="\r"&&text[i+1]==="\n")i++;
      endRow();
    }else if(ch==='"'&&value===""&&!closed)quoted=true;
    else if(closed||ch==='"')throw new Error("CSV");
    else value+=ch;
  }
  if(quoted)throw new Error("CSV");
  endRow();
  if(rows.length<2 || rows.length>1001 || rows.some(cols=>cols.length!==rows[0].length)) throw new Error("CSV");
  return rows;
}
export function mapCsv(rows:string[][],fields:(CsvField|"")[],states:{id:string;name:string}[]):CsvRecord[]{
  const used=fields.filter(Boolean);
  if(!used.includes("name")||new Set(used).size!==used.length)throw new Error("mapping");
  const priorities:Record<string,string>={"なし":"none","低":"low","中":"medium","高":"high","緊急":"urgent"};
  return rows.slice(1).map(row=>{
    const record:CsvRecord={};
    fields.forEach((field,i)=>{
      const value=row[i]?.trim();
      if(!field||!value)return;
      record[field]=field==="state_id"?states.find(s=>s.name===value)?.id??value:field==="priority"?priorities[value]??value:value;
    });
    return record;
  });
}
