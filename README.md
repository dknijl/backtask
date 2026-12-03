# Plane

Laravel・Svelte・SQLiteで動くプロジェクト管理ツールです。チームで課題、Wiki、添付ファイルを共有できます。Backlog互換モードは既定で有効で、ワークスペース設定から切り替えられます。

## インストール手順

Ubuntu 26.04で、このリポジトリのルートから実行します。

```sh
sudo apt update
sudo apt install composer php-cli php-curl php-gd php-intl php-mbstring php-sqlite3 php-xml php-zip nodejs npm
composer install
npm ci
npm run build
php artisan serve
```

初回は [管理画面](http://127.0.0.1:8000/god-mode/) で管理者を登録し、[Plane](http://127.0.0.1:8000/) でワークスペースを作成します。

**ONLYOFFICE Docs（任意）** を同じUbuntuホストで起動するには、Docker Engineを導入し、別のターミナルで公式コンテナを起動します。Planeの添付プレビューとの連携は未実装です。[Docker Engineの導入](https://docs.docker.com/engine/install/ubuntu/) · [ONLYOFFICE公式手順](https://helpcenter.onlyoffice.com/docs/installation/community/docker/installing/install)

```sh
sudo docker run -d --name onlyoffice --restart unless-stopped \
  -p 127.0.0.1:8080:80 -e JWT_SECRET="$(openssl rand -hex 32)" \
  -v onlyoffice-data:/var/www/onlyoffice/Data -v onlyoffice-lib:/var/lib/onlyoffice \
  -v onlyoffice-db:/var/lib/postgresql -v onlyoffice-logs:/var/log/onlyoffice \
  onlyoffice/documentserver
```

起動後、Ubuntuホストで `curl -fsS http://127.0.0.1:8080/healthcheck` が `true` を返せば準備完了です。

## ライセンス

[GNU Affero General Public License v3.0（AGPL-3.0-only）](LICENSE.txt)
