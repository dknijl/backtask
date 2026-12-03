# 元の Plane と Laravel 版の画面照合

Historical rewrite record. Source paths and comparison commands refer to the [archived checkout](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/docs/rewrite-inventory/frontend-reference.md). Current installation and verification instructions are in the [local guide](local.md).


元の Web と Admin をビルドすると、React Router の静的クライアントを Laravel と同じオリジンで実行できる。認証済みの元のサイドバー、課題詳細、プロフィール、分析グラフも SQLite 上のデータで描画できた。最初の比較ではログインに成功しても、ワークスペースの権限とサイドバー設定を返す API の不足により元の Web が権限エラーを表示した。ルートに到達しただけでは、この欠落は検出できなかった。

配布版は計画どおり Laravel に組み込んだ Svelte を使う。比較試験だけで元のクライアントを使い、DOM と API の両方を照合する。元の Space は公開ページの初期 HTML とルートデータを Node サーバーで生成するため、試験中だけ元の SSR をループバックアドレスで起動する。配布版の SQLite 起動にこのサーバーや元の pnpm ワークスペースは不要である。[設計計画](../full-rewrite.md)

## ルートの対象

| 対象 | 台帳の行数 | 照合内容 |
| --- | ---: | --- |
| Web | 70 | 元のビルド済み React Router マニフェスト・実装ファイル・Laravel のルート |
| Space | 6 | 同上。プレフィックスは `/spaces` |
| React Admin | 13 | 同上。プレフィックスは `/god-mode` |
| Svelte Admin の参照ページとエラー画面 | 7 | 元の実装ファイル・Laravel のルート |
| Live | 4 | HTTP ゲートウェイが個別に受け付ける。[実行試験](../../tests/Runtime/) |

合計100行のうち、Laravel に届く96行をルートコレクションと突き合わせる。固定 URL が汎用 404 やワークスペースのスラッグ用ルートに吸収された場合には不一致として記録する。標準ビューやプロフィールのように同じパラメーターが複数の画面を表すルートも展開する。ルート単位の結果と実際の参照ファイルは次の表で確認できる。[全ルート対応表](frontend-route-matrix.csv)

## ブラウザーで再現する

Laravel 版の依存関係と本番アセットを用意する。参照クライアントは元の pnpm ワークスペースで各アプリの `build` スクリプトを実行し、`apps/{web,admin,space}/build/client` と `apps/space/build/server/index.js` を用意する。元の Web・Admin はローカルの本物の HTML、JavaScript、CSS、画像を配信する。テストはブラウザーの外部通信を遮断し、同一オリジンの `/auth/` と `/api/` を一時 SQLite の Laravel に送る。

```sh
composer install
npm ci
npm run build
php tests/rewrite/frontend_routes.php
node tests/rewrite/frontend_reference.mjs
PLANE_PROBE_WORKSPACE_VIEWS=1 PLANE_PROBE_PROFILE_BOARD=1 PLANE_PROBE_EDITOR_SEARCH=1 PLANE_PROBE_NOTIFICATIONS=1 node tests/rewrite/frontend_reference.mjs
PLANE_UI_GALLERY=1 PLANE_UI_REFERENCE_GALLERY=1 node tests/rewrite/frontend_reference.mjs
```

最後のコマンドは、同じデータを使って元の Plane と Laravel 版をデスクトップとスマートフォンの両方で撮影する。終了時に表示されるディレクトリを引数に `node tests/rewrite/frontend_gallery_report.mjs <ディレクトリ>` を実行して、生成された `index.html` を開く。画面と表示幅を選ぶと、両方の画像と検証記録を並べて確認できる。

2026年12月3日の全体照合では、Web・Admin・Spaceの110画面・状態を各クライアントで1440pxと390pxの2幅で撮影した（計440枚）。Laravel・Svelte側の220件で、想定したHTTPステータス、API失敗・ブラウザー例外・画面全体の横はみ出しが各0件であることを確認した。比較元のWebとAdminは保存した元のアプリ、公開Spaceは元のSSRを使用し、架空チームのデータは両者で共有した。バーンダウン、モジュール進捗やプロフィール活動のように、見た目で発見した差は操作試験でも照合している。

互換モードでは、ワークスペース管理者の57画面・状態をChromium、WebKit、Firefoxで撮影した。各エンジンで1440、1024、768、390pxの4幅を確認し、計684枚を保存した。課題の担当・期限、Wikiの本文・改訂履歴、共有ファイル、アーカイブ済みプロジェクトには架空チームのデータを使った。ギャラリーでは画面ID、ブラウザー、表示幅を選べる。撮影時にAPIエラー、ブラウザー例外、ページ全体の横はみ出しも確認する。[撮影シナリオ](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/tests/rewrite/backtask_gallery.mjs)・[互換モードの操作試験](../../tests/frontend/browser/backtask-mode.mjs)

```sh
for engine in chromium webkit firefox; do
  PLANE_TEST_ENGINE="$engine" PLANE_TEST_SUITE=backtask PLANE_TEST_COMPAT_GALLERY="/tmp/plane-backtask-$engine" node tests/frontend/browser/sqlite.mjs || exit 1
done
node tests/rewrite/backtask_gallery_report.mjs /tmp/plane-backtask-gallery /tmp/plane-backtask-chromium /tmp/plane-backtask-webkit /tmp/plane-backtask-firefox
```

元のPlaneとの比較試験では、先頭管理者、チーム、プロジェクト、課題を新規作成する。一時 SQLite とサーバーは終了時に破棄する。標準出力に表示する新規ディレクトリに PNG と `reference.json` が残る。各項目に描画後の URL、端末幅、見出し、本文、リンク、読み込んだ CSS、API ステータスとブラウザー例外を含む。パスワードやセッション値を記録しない。[比較ランナー](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/tests/rewrite/frontend_reference.mjs)・[全画面ギャラリー](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/tests/rewrite/frontend_gallery.mjs)

## 照合した操作

- ホーム、通知、下書き、付箋、アクティブサイクル、分析2画面、個人プロフィール5画面を元クライアントと Laravel 版の双方で開く。各画面をデスクトップ（1440 × 950）とモバイル（390 × 844）で記録する。12画面・2クライアント・2サイズの48件で、API エラーや JavaScript 例外を検出する。Community Edition のアクティブサイクルは元と同じアップグレード案内を表示する。初回ツアーの歓迎文と開始・辞退ボタンは、元の日本語環境でも英語で表示された。[元のツアー](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps/web/components/onboarding/tour/root.tsx)
- Laravel 版の実際の操作でツアーを閉じ、チェックリストとクイックリンクの保存、付箋の作成・編集・削除、状態・担当者・ラベル・サイクル・モジュール・期日を設定した下書きの保存・再編集・課題化、閲覧した課題がホームに残ること、プロフィールのリスト／ボード切替と優先度による絞り込み、分析表示の条件変更を検証する。各操作後の再読み込みや API 検索で保存結果を確認する。[個人画面のブラウザー試験](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/tests/rewrite/personal_journey.mjs)
- 課題詳細、アーカイブ一覧・詳細、ワークスペースの4標準ビューは元の Web で追加検証できる。標準ビューが送る `filters={}`、`sub_issue=false`、`layout=spreadsheet` を含むリクエストをそのまま実行する。元のエディターにメンションを入力し、親課題の検索を開く検証では、入力した語で実際のユーザーが返ることと、親候補の API が表示まで成功することを確認する。ログイン、Admin の初期設定と全般、Space の公開ホームも記録する。
- チーム内で課題を割り当て、受信者の画面から通知を開き、アーカイブ後に戻す。作成者フィルターと3日間のスヌーズを指定し、スヌーズ解除後の受信箱を再読み込みする。API 回帰試験では別ユーザーの通知・下書き・付箋を読み書きできないこと、プロジェクト権限を失うと履歴を読めなくなることを確認する。[チーム操作](../../tests/frontend/browser/comments.mjs)・[権限と永続化](../../tests/Feature/Rewrite/PersonalWorkspaceTest.php)

| 比較例 | 元の Web | Laravel 版 |
| --- | --- | --- |
| デスクトップの下書き | [元画面](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/docs/rewrite-inventory/reference/ui/reference-desktop-drafts.png) | [Svelte 画面](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/docs/rewrite-inventory/reference/ui/native-desktop-drafts.png) |
| モバイルの通知 | [元画面](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/docs/rewrite-inventory/reference/ui/reference-mobile-notifications.png) | [Svelte 画面](https://github.com/dknijl/backtask/blob/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/docs/rewrite-inventory/reference/ui/native-mobile-notifications.png) |

この試験の判定対象はルート、データ取得、例外、個別に記述した操作である。画像の座標、余白、全メニュー内の操作まで自動判定するには、比較したい領域や操作を試験に加える必要がある。
