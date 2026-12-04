# BackTask

Laravel・Svelte・SQLiteで動くプロジェクト管理ツールです。チームで課題、Wiki、添付ファイルを共有できます。Backlog互換モードは既定で有効で、ワークスペース設定から切り替えられます。

## インストール手順

Ubuntu 26.04で、リポジトリのルートから実行します。

```sh
sudo apt update
sudo apt install composer php-cli php-curl php-gd php-intl php-mbstring php-sqlite3 php-xml php-zip nodejs npm
composer install
npm ci
npm run build
```

**Officeプレビュー**を使う場合は、Docker EngineとComposeを導入し、Laravelと同じユーザーで以下を実行します。ONLYOFFICEは専用ディレクトリを介してOffice文書をPDFに変換します。PDFのプレビューはLaravelとSvelteだけで使えます。[Dockerの導入手順](https://docs.docker.com/engine/install/ubuntu/)

```sh
./deployments/onlyoffice/start.sh
```

**MarkItDownで添付本文を検索**する場合は、以下も実行します。標準のPHP抽出は追加設定なしで使えます。

```sh
sudo apt install python3-venv
python3 -m venv .venv
.venv/bin/pip install 'markitdown[pdf,docx,xlsx,pptx]==0.1.6'
```

`php artisan serve` を実行し、[管理画面](http://127.0.0.1:8000/god-mode/) で管理者を登録します。その後、[BackTask](http://127.0.0.1:8000/) でワークスペースを作成します。

## ライセンス

[GNU Affero General Public License v3.0（AGPL-3.0-only）](LICENSE.txt)
