/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */
const labels = {
  conflictReview:["別のメンバーがこの課題を更新しました。入力した内容を残したまま、最新の課題を確認できます。","Another member updated this issue. Review the latest version while keeping your changes."],
  compareCurrent:["最新の版を確認","Review latest version"],useVersion:["この版を基準に編集を続ける","Continue editing this version"],mention:["メンション","Mention"],
  notifyRecipients:["通知先","Notify members"],previousIssue:["前の課題","Previous issue"],nextIssue:["次の課題","Next issue"],quoteReply:["引用して返信","Quote in reply"],copyKey:["課題番号をコピー","Copy issue identifier"],sharedFiles:["関連する共有ファイル","Linked project files"],
  yesterday:["昨日","Yesterday"],last7:["過去7日間","Last 7 days"],last30:["過去30日間","Last 30 days"],last90:["過去3か月","Last 3 months"],
  maintenance:["メンテナンス中です。しばらくしてから再読み込みしてください。","Maintenance is in progress. Reload in a moment."],supportId:["問い合わせ用ID","Support reference"],notified:["通知された課題","Notified issues"],
  dueThisWeek:["今週が期限","Due this week"],seeAll:["すべて見る","View all"],
  librarySearch:["横断検索","Workspace search"],watchList:["ウォッチ一覧","Watching"],crossGantt:["横断ガント","Workspace Gantt"],watchNote:["自分用のメモ","Private watch note"],undated:["日付未設定","Unscheduled"],changeType:["最新の更新","Latest change"],
  duplicateIssue:["課題を複製","Duplicate issue"],moveIssue:["課題を移動","Move issue"],destination:["移動先プロジェクト","Destination project"],copyScope:["本文・属性・添付を新しい課題にコピーします。コメントと更新履歴は元の課題で参照できます。","Copy the description, fields and attachments. Comments and history stay on the original issue."],moveScope:["コメントと添付は移動先のメンバーが閲覧できます。同名の属性と参加中の担当者を引き継ぎ、元のプロジェクトの親子・関連・サイクル・購読を解除します。","Comments and attachments become visible in the destination. Matching attributes and current assignees carry over. Source hierarchy, relations, cycles and subscriptions are removed."],moveError:["処理できませんでした。最新の属性、権限と課題の状態を確認してください。","Check the current issue, permissions and destination fields."],trash:["削除済みの課題","Deleted issues"],restoreIssue:["課題を復元","Restore issue"],
  milestones:["マイルストーン","Milestones"],noMilestone:["マイルストーンはまだありません。","No milestones yet."],burndown:["バーンダウン","Burndown"],countBasis:["現在このマイルストーンに含まれる課題の残件数（実線）と計画（破線）","Remaining issues currently in this milestone (solid) and plan (dashed)"],series:["日別の件数","Daily counts"],ideal:["計画","Plan"],remaining:["残件数","Remaining"],missingHistory:["履歴不足","History unavailable"],noPlan:["開始日と期限日を設定すると計画を表示できます。","Set a start and due date to chart the plan."],
  earlier:["同じ状態内で上へ移動","Move up within status"],later:["同じ状態内で下へ移動","Move down within status"],
  schedule:["日程を変更","Change dates"],undoDates:["日程を元に戻す","Undo date change"],dateOrder:["期限日は開始日以降に設定してください。","Due date must be on or after the start date."],exportPrint:["出力・印刷","Export and print"],print:["印刷","Print"],cardDetails:["カードの詳細","Card details"],
  bulk:["一括更新","Bulk update"],csvImport:["CSV登録","Import CSV"],lastBatch:["前回の処理結果","Previous batch"],encoding:["文字コード","Encoding"],allMatching:["検索結果すべてを選択","Select all matching issues"],targets:["更新する課題","Issues to update"],changeField:["更新する項目","Field to update"],badCsv:["CSVを読み込めません。文字コード、列数、引用符と行数（最大1,000件）を確認してください。","Check the CSV encoding, column count, quotes and 1,000-row limit."],badPreview:["プレビューを作成できません。項目の割り当てと入力内容を確認してください。","Check column mappings and input values before previewing."],applied:["反映済み","Applied"],pending:["未反映","Ready"],duplicate:["同じ内容の行があります。","Duplicate row."],stale:["課題が変更されました。最新の内容でプレビューを作り直してください。","Issue changed. Preview again using the current version."],invalidRow:["指定した値を確認してください。","Check the supplied values."],applyRows:["反映する","Apply rows"],
  insertMarkdown:["Markdownを挿入","Insert Markdown"], documentFile:["ドキュメントの添付ファイル","Document attachment"], issueFile:["課題の添付ファイル","Issue attachment"], wikiFile:["Wikiの添付ファイル","Wiki attachment"], sharedFile:["共有ファイル","Shared file"],
  mode:["Backlog互換モード","Backlog compatibility mode"], modeHelp:["初期設定はオンです。オフにすると、このワークスペースの全員が標準のBacktask画面を使うようになります。","On by default. Turn this off to use the standard Backtask interface for everyone in this workspace."],
  operations:["運用管理","Administration"],subscription:["カレンダー購読","Calendar subscription"],
  hierarchy:["親子課題","Issue hierarchy"],parentOnly:["親課題","Parent issues"],personalMenu:["個人メニュー","Personal navigation"],recentPages:["最近見た項目","Recent"],favoritePages:["お気に入り","Favorites"],
  dashboard:["ダッシュボード","Dashboard"],home:["プロジェクトホーム","Project home"],issues:["課題","Issues"],add:["課題の追加","Add issue"],board:["ボード","Board"],gantt:["ガントチャート","Gantt chart"],
  wiki:["Wiki","Wiki"],files:["ファイル","Files"],docs:["ドキュメント","Documents"],teams:["チーム","Teams"],projects:["プロジェクト","Projects"],settings:["プロジェクト設定","Project settings"],
  status:["状態別の課題","Issues by status"],changes:["最近更新された課題","Recently updated issues"],none:["該当する課題はありません","No matching issues"],selectProject:["プロジェクトを選択","Select a project"],advanced:["詳細検索","Advanced search"],from:["期限の開始","Due from"],to:["期限の終了","Due until"],sort:["並び順","Sort by"],newest:["登録日が新しい順","Newest first"],updated:["更新日が新しい順","Recently updated"],due:["期限が早い順","Earliest due date"]
} as const;
export function bt(key:keyof typeof labels) { return labels[key][document.documentElement.lang.startsWith("ja")?0:1]; }
