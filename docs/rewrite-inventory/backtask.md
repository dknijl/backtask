# Backlog互換モードの検証

新規ワークスペースと、まだ設定を保存していない既存ワークスペースでは、Backlog互換モードがオンになり、プロジェクト用の左メニューが表示される。管理者は「ワークスペース設定 → 一般」でオフにして標準のPlane画面に切り替えられる。保存済みのオン・オフはそのまま適用される。課題とメンバーシップは標準画面と同じデータを参照する。切り替えはワークスペースごとにLaravelで保存する。

実装対象はルートのLaravelとSvelteで、旧実装と比較する場合は [591be89](https://github.com/dknijl/backtask/tree/591be89b0ef2ca8c1e5d25897bb7a87b8612926d/apps) を参照。ルートのComposerとnpmのlockfileで依存を固定している。Laravelがアクセス権を確認してBladeから画面データを渡し、ViteでビルドしたSvelteのWeb、Admin、Spaceの各エントリーがブラウザーで描画する。[起動手順](local.md)・[画面の起動処理](../../resources/js/surface.ts)・[標準Planeとの比較](frontend-reference.md)

## 照合条件

旧スキーマ（移行番号000022まで）で7つのワークスペースを用意し、管理者がオン・オフを0回、1回、2回保存する全7通りを通常のAPIで試した。各ワークスペースで一般メンバーの変更を拒否し、現行への移行前、移行直後、移行・初期データ投入をもう一度実行した後に、保存状態とチーム一覧へのアクセスを照合した。SQLiteとPostgreSQL 16.16の両方で、未設定はオンのまま、明示設定は管理者が最後に選んだ値のまま維持された。[設定履歴の回帰試験](../../tests/Feature/Rewrite/WorkspaceModeUpgradePropertyTest.php)

| 対象 | SQLiteとPostgreSQL 16.16で照合した条件 |
| --- | --- |
| チーム経由の参加 | 2チームの付与・解除を並べた全6順序。チームだけのゲストとメンバーに加え、各操作の前後でメンバーまたは管理者として直接追加する10人を用意した。操作ごとにAPIの名簿を照合した。同じ時刻に続けて最後のチームから外した場合も退会を記録できる。[チーム試験](../../tests/Feature/Rewrite/TeamGrantOrderPropertyTest.php) |
| アーカイブ | ワークスペースとプロジェクトの役割各3種、ゲストの閲覧設定2種、両方の参加資格の有効・無効4通りを組み合わせた72条件で、本人・他人の課題への直リンク、書き込み拒否、復元権限を照合した。[アーカイブ試験](../../tests/Feature/Rewrite/ProjectArchiveAccessPropertyTest.php) |
| 課題の移動 | 番号の異なる3プロジェクト間を2回移動。移動・削除・復元の各段階で、経由した各プロジェクトへの参加状況と現在のゲスト閲覧権限を変えた計72条件を照合した。旧番号の転送、各段階で署名したURLからのファイル取得、移動元に複製したファイルの独立した権限とバイト列を確認した。[移動試験](../../tests/Feature/Rewrite/TransferredIssueLinksPropertyTest.php) |

- 2026年12月3日版の計画にある95項目を台帳に記録した。85項目で記載した操作をローカル検証し、認証設定2項目は自己ホスト構成で動く範囲を確認した。共有ファイルのデスクトップ接続1項目は提供方針を記録した。残り7項目は計画の対象外。各行に操作、役割、確認した幅、ソースと試験を記載している。[画面台帳](backtask.csv)
- 比較元にはNulabの公開資料を使った。ログインが必要なBacklog実機での照合は未実施。プロジェクトの左メニュー、複合検索、Wikiはそれぞれ公式ヘルプに照合した。[プロジェクトのメニュー](https://support-ja.backlog.com/hc/ja/articles/360032302974)・[課題検索](https://support-ja.backlog.com/hc/ja/articles/360035642594)・[Wiki](https://support-ja.backlog.com/hc/ja/categories/360002269133)
- ローカルのテストでは使い捨てSQLiteと架空のユーザーを使う。ワークスペース管理者、メンバー、別のワークスペース、プロジェクト未参加者のモード取得・変更を検証する。日付と日本語キーワードを組み合わせて対象を絞り、恒久URLから検索条件に戻れること、ボードで更新した状態が課題とガントに反映されること、切替前後で標準Planeの個人表示設定が等しいことを確認する。[権限と検索](../../tests/Feature/Rewrite/BacktaskModeTest.php)・[ブラウザー操作](../../tests/frontend/browser/backtask-mode.mjs)

```sh
php vendor/bin/phpunit --filter Backtask
npm run check:frontend
npm run build
PLANE_TEST_SUITE=backtask node tests/frontend/browser/sqlite.mjs
```

`PLANE_TEST_ENGINE` は `chromium`、`webkit`、`firefox` を指定できる。`PLANE_TEST_SCREENSHOT_DIR` を指定すると1440、1024、768、390pxの画面を保存する。各エンジンには、このリポジトリのPlaywrightに対応するブラウザーバイナリが必要になる。

同じシナリオを3エンジンで実行し、ボードのドラッグ移動、競合時の表示復帰、ガントの日程変更と取り消し、CSVの部分再試行、課題の複製・移動・復元まで確認した。課題の旧番号と添付URLは、移動後にも現在のアクセス権を確認する。アーカイブしたプロジェクトの課題はメンバーが旧番号から読める。復元には管理者の権限が必要になる。[移動と添付の試験](../../tests/Feature/Rewrite/BacktaskTransferTest.php)・[アーカイブの権限](../../tests/Feature/Rewrite/BacktaskModeTest.php)

バーンダウンは選んだマイルストーンに現在属する課題の件数を基準にし、状態変更の履歴をプロジェクトの日付に合わせて集計する。期間後に課題の所属を変えると過去の集計対象も変わる。ホームから計画線、残件数、日別の数値を確認できる。[集計処理](../../app/Backtask/MilestoneBurndown.php)・[チャート試験](../../tests/Feature/Rewrite/BacktaskChartTest.php)

## 課題の本文と添付ファイル

課題の説明、コメント、プロジェクトとSpaceの課題受付では「Markdown」で見出し、リスト、リンク、言語名付きのコードフェンスを入力できる。「プレビュー」で保存前の表示を確認する。コードの色は画面のライト・ダーク設定に合わせて切り替わる。既存の文書にMarkdownで表せない書式がある場合は、リッチテキストで編集できる。[課題とコメントの操作試験](../../tests/frontend/browser/markdown.mjs)

課題の作成・編集・詳細、Wiki、Planeの共同編集文書、共有ファイルでは、添付欄（共同編集文書では本文）にファイルをドロップするか、ファイル選択ボタンから追加する。共同編集文書では「Markdownを挿入」で、本文のカーソル位置に見出しやコードブロックを追加できる。ワークスペースの検索（Ctrl / ⌘ + K）ではファイル名と抽出済みの本文を検索できる。互換モードの「横断検索」で「ファイル」を選ぶと、一致した箇所と添付先を確認できる。権限の変更は次の検索から件数と抜粋にも反映される。[実画面での権限変更試験](../../tests/frontend/browser/search-highlight.mjs)

本文検索の対象は TXT、Markdown、CSV、TSV、ログ、JSON、テキストを含むPDF、DOCX、XLSX、PPTX。入力の上限は1ファイル8 MiB、索引に保存する本文の上限は128 KiB。画像のみのPDF、暗号化された文書、対象外形式はファイル名で探せる。アップロード後にLaravelのキューで抽出し、既存の添付はスケジューラーが順次処理する。ストレージの復旧後などに抽出をやり直す場合は `php artisan plane:index-attachments --retry` を使う。[JINの添付検索](https://github.com/askdkc/jin#ファイル本文検索)・[形式と権限の試験](../../tests/Feature/Rewrite/AttachmentSearchTest.php)

## 私有プロジェクトの役割別検証

6人が独立したChromeのセッションから同じ私有プロジェクトにアクセスし、課題一覧、Wiki、共有ファイル、管理リンクを1440×900と390×844で確認した。画面で実行できる操作と、同じセッションによるAPIの結果を照合している。ゲストが自分の課題だけを閲覧できる設定を使った。[役割別のブラウザー試験](../../tests/frontend/browser/backtask-roles.mjs)

| ワークスペースとプロジェクトでの役割 | 実際に確認した操作 |
| --- | --- |
| 両方の管理者 | プロジェクトの連携設定とワークスペースの運用管理を開く。本人が作成した非公開Wikiと添付を取得する |
| 一般メンバー兼プロジェクト管理者 | 連携設定を開く。ワークスペースの運用管理は403、別の所有者の非公開Wikiは404になる |
| 両方の一般メンバー | Wikiを編集して保存し、共有ファイルをアップロードする。管理者のセッションで本文とファイルのバイト列を確認する |
| 両方のゲスト | 自分が作成した課題、プロジェクト公開のWiki、共有ファイルを閲覧する。新しい課題の登録、Wiki編集、アップロードは403になる |
| プロジェクトに未参加の一般メンバー | プロジェクト一覧に対象が出ず、課題・Wiki・共有ファイルの直接アクセスも403になる |
| チーム経由で参加した一般メンバー | Wiki編集を開始する。管理者が最後のチーム権限を外すと、同じログインの保存要求が403になる。画面には権限の失効を表示し、入力した下書きをブラウザーに保持する。その後は直接アクセスでも画面・APIともに403になる |

`PLANE_TEST_SUITE=roles npm run test:frontend:sqlite` で、独立した一時SQLiteを作成して再実行できる。`PLANE_TEST_ROLE_GALLERY` に出力先を指定すると、参加時と権限解除後を含む7つの状態の画面56枚と、役割別の索引 `index.html` を保存する。

## 性能のローカル測定

Apple M6（論理12コア、メモリ32 GiB）、macOS 27.2、PHP 8.6.0、SQLiteで計測した。2スペースに各1プロジェクト、各1万課題と300件のWikiを作成した。DBは18,518,016バイト、同時クライアント数は1、1ページ50件。両プロジェクトのモードを入れ替えて、1条件30回の温キャッシュ計測を行った。計測対象はHTTP応答の受信とJSON解析まで。[計測スクリプト](../../tests/rewrite/performance.mjs)

| API | 標準 p50 / p95 | 互換モード p50 / p95 |
| --- | --- | --- |
| 課題一覧 | 287 / 368 ms | 288 / 387 ms |
| 日本語検索（2,000件一致） | 220 / 285 ms | 234 / 272 ms |

```sh
PLANE_TEST_SUITE=performance PLANE_PERFORMANCE_RECEIPT=/tmp/plane-performance.json node tests/frontend/browser/sqlite.mjs
```

実行ごとに独立したSQLiteを作成し、各応答の総件数と所属プロジェクトを照合する。JSONには初回の所要時間、温キャッシュの各試行、転送バイト数も含まれる。

## メールでの課題登録とプロジェクト Webhook

プロジェクト設定の「インテグレーション」で課題登録用のアドレスを発行し、送信を許可するプロジェクトメンバーを選ぶ。設定を無効化すると受信が止まる。再発行すると以前のアドレスは失効する。管理者は受理ログから登録した課題を開ける。添付の検査や必須属性の検証で失敗した場合は、課題自体も作成されない。[Backlog のメール登録手順](https://support-ja.backlog.com/hc/ja/articles/360036147793)・[保存と権限の試験](../../tests/Feature/Rewrite/BacktaskIntegrationsTest.php)

同じマシンのメールクライアントから使うには、例えば `PLANE_INBOUND_SMTP_PORT=2525 php artisan serve` で起動し、送信先サーバーに `127.0.0.1:2525` を設定する。SMTP AUTH PLAIN のユーザー名は本人の登録メールアドレス、パスワードは本人が発行した個人アクセストークンを使う。MIME の From とエンベロープの差出人も照合する。メッセージ全体の上限は8 MiB、添付は最大16点。再送時は Message-ID を保つと、同じアドレス・登録者の課題が重複しない。この検証範囲はループバックでの SMTP 投稿で、外部 MX や公開 SMTP/TLS の受け付けには別途メール基盤が必要になる。[実 SMTP と Chrome の試験](../../tests/frontend/browser/backtask-integrations.mjs)

Webhook はプロジェクト、課題、コメント、サイクル、モジュールから選択し、同じプロジェクトのイベントを Plane 形式で送る。登録時に表示されるシークレットで、受信側が生のリクエスト本文に対する HMAC-SHA256 を計算して `X-Plane-Signature` と照合できる。送信履歴にはイベント・時刻・HTTP ステータスを表示する。ローカルでの再検証は `PLANE_TEST_SUITE=integrations node tests/frontend/browser/sqlite.mjs` で実行する。この試験は一時的な受信口を localhost に作り、登録用アドレスの失効、添付のバイト列、署名と HTTP 204 を確かめる。[Backlog の Webhook 操作](https://support-ja.backlog.com/hc/ja/articles/360036147713-Webhook)・[配信の実装](../../app/Jobs/SendWebhook.php)

## 共有ファイルへの接続

F04 の比較元には、共有フォルダーの URL をコピーして Windows のエクスプローラーや macOS の Finder から WebDAV で開く操作がある。自己ホスト版はブラウザーでのフォルダー管理、アップロード、プレビュー、権限を確認して配信するダウンロードを提供する。WebDAV サーバーと専用の接続 URL は提供しておらず、共有ファイル画面にも接続ボタンは表示しない。[Backlog のデスクトップ接続手順](https://support-ja.backlog.com/hc/ja/articles/360036145393)・[ブラウザーでのファイル操作試験](../../tests/frontend/browser/backtask-files-teams.mjs)

## 認証とセキュリティ設定

インスタンス管理者はローカルパスワード、メールコード、OAuth プロバイダーを設定する。個人はブラウザーからパスワードの再設定・変更、サインアウトと再ログインができる。Web と公開 Space の Gitea ボタンから、ローカル IdP の認証を経て元の画面に戻れる。公開ボードではログイン前のカンバンと選択中の課題が開き、本人の投票が再読込後も残ることを確認した。アプリ内の TOTP 登録・回復コード、ワークスペース単位の二段階認証強制や IP 制限の設定画面は未提供。IdP の認証要件と、リバースプロキシなどのネットワーク制御は各環境で管理する。[Backlog のスペース設定](https://support-ja.backlog.com/hc/ja/categories/360002262234)・[個人のパスワードと二段階認証](https://support-ja.backlog.com/hc/ja/articles/360036146173)・[認証受け入れ試験](../../tests/Runtime/identity_acceptance.py)・[管理画面の操作](../../tests/frontend/browser/provider-settings.mjs)

## 組織の設定・招待と個人の通知

互換モードでは、スペース管理者がプロジェクトを作成できる最低ロールと、新しく参加する人の既定言語を設定できる。Wiki のテキスト形式はプロジェクトごとに上書きできる。Backlog 記法は見出し・一覧・太字・斜体・打ち消し・表・リンク・引用・コードに対応する。Wiki のプレビューと出力に同じ変換を使う。課題のリッチエディターは従来の編集方式を使う。[プロジェクトの基本設定](https://support-ja.backlog.com/hc/ja/articles/360035643234)・[記法の実装](../../app/Backtask/BacklogMarkup.php)

互換モードで新しく発行したスペース・プロジェクト招待の有効期限は7日間。期限後は招待者が新しいリンクを発行する。スペースを脱退して再び参加した人には、以前の非公開プロジェクトへのアクセスを個別に付与する。スペースのプロジェクト管理一覧からは、プロジェクト名やキーで絞り込み、各プロジェクトの設定・アーカイブ・削除に進める。削除後の監査には対象 ID が残る。[組織の設定・招待・配送境界の試験](../../tests/Feature/Rewrite/AccountAdministrationTest.php)

個人設定では通知の種類と、5分・毎時・毎日のメール頻度を選べる。毎時・毎日はUTCの時間・日付の境界でまとめる。受信トレイで既読にしても配信対象は維持する。SMTP の設定があるときにスケジューラーが対象をキューへ入れる。独立したSQLite・SMTP受信箱と3つのChromeプロフィールを使う試験は `PLANE_TEST_SUITE=administration node tests/frontend/browser/sqlite.mjs` で実行できる。管理者による作成制限・プロジェクト削除、ゲストの脱退・再参加、既読後の実配送、個人 API キーの失効も確認する。[ブラウザーの受け入れ試験](../../tests/frontend/browser/administration.mjs)
