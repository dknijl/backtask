/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
export type AttributeKind="types"|"categories"|"versions";
export type Attribute={
  id:string;name:string;position:number;is_default?:boolean;color?:string;title_template?:string;body_template?:string;
  start_date?:string|null;due_date?:string|null;description?:string;archived?:boolean;
  progress?:{total:number;completed:number};
};
export type CustomKind="text"|"paragraph"|"number"|"date"|"select"|"multiple"|"checkbox"|"radio";
export type CustomField={id:string;name:string;kind:CustomKind;description?:string;required:boolean;position:number;options:string[];type_ids:string[]};
export type CustomValue=string|string[]|number|null;
export type Catalog=Record<AttributeKind,Attribute[]>&{may_manage:boolean;custom_fields:CustomField[]};
export type Selection={custom_fields:Record<string,CustomValue>;type_id:string;category_ids:string[];version_ids:string[];milestone_ids:string[]};
export const labels={
  display:["表示・設定の移行","Display and settings transfer"],accent:["プロジェクトカラー","Project color"],
  wiki_tree:["Wiki を階層表示する","Display the Wiki hierarchy"],wiki_images:["Wiki の画像を本文に表示する","Show Wiki images inline"],parent_issues:["新しい親子関係を許可する","Allow new issue hierarchies"],gantt:["ガントチャートを表示する","Show Gantt chart"],shared_files:["共有ファイルを利用する","Enable shared files"],
  transfer:["設定のエクスポートとインポート","Export and import settings"],settingsFile:["設定ファイル","Settings file"],settingsJson:["設定 JSON","Settings JSON"],previewConfig:["設定差分を確認","Preview settings changes"],applyConfig:["差分を適用","Apply changes"],changes:["変更内容","Changes"],noChanges:["変更はありません。","No changes."],backups:["適用前の設定","Previous configurations"],restoreConfig:["この設定を復元","Restore this configuration"],applied:["設定を適用しました。","Settings applied."],restored:["復元済み","Restored"],configError:["設定を処理できませんでした。設定ファイル、使用中の項目、ほかの変更を確認してください。","Could not process these settings. Check the file, assignments and concurrent changes."],
  seed:["初期設定","Initial configuration"],emptyProject:["空のプロジェクト","Empty project"],sample:["サンプル課題を作成","Create sample issues"],clone:["参加中のプロジェクト設定を複製","Copy a project's settings"],fromFile:["設定ファイルを読み込む","Import a settings file"],
  custom:["カスタム属性","Custom fields"],fieldKind:["形式","Field type"],required:["必須","Required"],copy:["他プロジェクトからコピー","Copy from another project"],options:["選択肢（1行に1つ）","Options (one per line)"],applies:["対象の種別（未選択はすべて）","Applicable types (none means all)"],
  text:["文字列","Text"],paragraph:["文章","Long text"],number:["数値","Number"],date:["日付","Date"],select:["単一リスト","Single list"],multiple:["複数リスト","Multiple list"],checkbox:["チェックボックス","Checkboxes"],radio:["ラジオ","Radio buttons"],
  title:["課題の属性","Issue attributes"],types:["種別","Issue type"],categories:["カテゴリー","Categories"],
  versions:["発生バージョン","Affected versions"],milestones:["マイルストーン","Milestones"],versionsTab:["バージョン・マイルストーン","Versions and milestones"],
  order:["表示順","Display order"],titleTemplate:["件名のテンプレート","Issue title template"],bodyTemplate:["本文のテンプレート","Issue description template"],
  archive:["アーカイブ済み","Archived"],inUse:["この属性は使用中です。課題と下書きから外してから削除してください。","This attribute is used by issues or drafts. Remove those assignments before deleting it."],
  error:["設定を保存できませんでした。入力とアクセス権を確認してください。","Could not save these settings. Check the fields and permissions."],
  progress:["完了","Completed"],fetchError:["課題の属性を読み込めませんでした。","Could not load issue attributes."],
  confirm:["削除を確定","Confirm deletion"],unnamed:["未設定","Unspecified"],empty:["登録されていません。","No entries yet."],
} as const;
export const at=(key:keyof typeof labels)=>labels[key][document.documentElement.lang.startsWith("ja")?0:1];
export function selected(input?:Partial<Selection>):Selection{
  return {custom_fields:{...input?.custom_fields},type_id:input?.type_id??"",category_ids:[...(input?.category_ids??[])],version_ids:[...(input?.version_ids??[])],milestone_ids:[...(input?.milestone_ids??[])]};
}
export function changed(current:Selection,original:Selection):Partial<Selection>{
  const result:Partial<Selection>={};
  const custom=Object.fromEntries(Object.entries(current.custom_fields).filter(([key,value])=>JSON.stringify(value)!==JSON.stringify(original.custom_fields[key])));
  if(Object.keys(custom).length) result.custom_fields=custom;
  if(current.type_id && current.type_id!==original.type_id) result.type_id=current.type_id;
  for(const field of ["category_ids","version_ids","milestone_ids"] as const){
    if(current[field].length!==original[field].length || current[field].some(id=>!original[field].includes(id))) result[field]=current[field];
  }
  return result;
}
