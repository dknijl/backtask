# Backtask

Laravel・Svelte・SQLiteで動くPlaneベースのプロジェクト管理ツールです。チームで課題、Wiki、添付ファイルを共有できます。Backlog互換モードは既定で有効で、ワークスペース設定から切り替えられます。

## インストール手順

Ubuntu 26.04 に新規インストールする場合は、リポジトリのルートから実行します。

```sh
sudo apt update
sudo apt install composer php-cli php-curl php-gd php-intl php-mbstring php-sqlite3 php-xml php-zip nodejs npm
composer run setup
```

SQLite は追加設定なしで使えます。`composer run setup` が依存関係をインストールし、`.env` の作成、キー生成、`database/database.sqlite` のマイグレーション、画面のビルドまで実行します。PostgreSQL を使う場合は、先に `.env.example` を `.env` にコピーし、接続先を指定してから `composer run setup` を実行してください。

**旧版からの更新時**は既存のキーと接続先を引き継いでください。旧版が生成した `storage/framework/plane/app.key` を使っている場合は、その内容を `.env` の `APP_KEY` に設定します。旧配置の SQLite を使う場合は、そのファイルの絶対パスを `DB_DATABASE` に設定してから `php artisan migrate` を実行してください。

**Office 文書のプレビューと添付本文の検索**を使う場合は、Docker Engine と Compose を用意し、次を実行します。初回の導入にも、以前の起動で変換用ディレクトリが root 所有になった場合の復旧にも同じコマンドを使えます。[Ubuntu の Docker 導入手順](deployments/onlyoffice/docker-ubuntu.md)

```sh
sudo apt install python3-venv acl
sudo ./deployments/onlyoffice/start.sh
```

既定では sudo を呼んだユーザーで変換します。PHP-FPM を使う場合は、このサイトのプールに設定したユーザーとグループを指定してください。たとえばプールの設定が `user = www-data`、`group = www-data` の場合は、次のコマンドを使います。

```sh
sudo ./deployments/onlyoffice/start.sh --php-user www-data:www-data
```

スクリプトは ONLYOFFICE の共有ディレクトリの権限を整え、ワーカーを起動します。MarkItDown は既存の Python 仮想環境を検査し、不足している依存関係をインストールします。最後に指定した PHP ユーザーでテスト用 DOCX を開き、PDF 変換と本文抽出の両方を確認します。Word のプレビューは PHP から共有ディレクトリ経由で ONLYOFFICE に変換を依頼します。Laravel のキューワーカーを使うのは添付本文の検索用インデックスを作成するときです。MarkItDown の設定を変更した場合は、稼働中の `domain` キューワーカーを再起動して設定を反映してください。どちらの機能も接続先 URL の設定は不要です。[保存先の変更とコンテナ構成](deployments/onlyoffice/README.md)

Word（.docx）のプレビューでは、ONLYOFFICE が変換した PDF を表示します。変換サービスの停止や変換エラーが起きた場合は、8 MiB 以下の DOCX から本文を抽出し、最大 128 KiB まで表示します。「再試行」で図表や書式を含むプレビューを開き直せます。

`php artisan serve` を実行し、[管理画面](http://127.0.0.1:8000/god-mode/) で管理者を登録します。その後、[Backtask](http://127.0.0.1:8000/) でワークスペースを作成します。

## ライセンス

[GNU Affero General Public License v3.0（AGPL-3.0-only）](LICENSE.txt)
