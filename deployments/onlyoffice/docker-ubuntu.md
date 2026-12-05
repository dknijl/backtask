# UbuntuでのDocker EngineとComposeの導入

OfficeプレビューはDocker EngineとDocker Compose v2を使います。Ubuntu 26.04での導入手順です。Ubuntu以外の環境では、[Docker公式のインストール手順](https://docs.docker.com/engine/install/)を参照してください。

## Docker公式APTリポジトリを登録してインストール

```sh
sudo apt update
sudo apt install ca-certificates curl
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc

. /etc/os-release
 echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu ${UBUNTU_CODENAME:-$VERSION_CODENAME} stable" | sudo tee /etc/apt/sources.list.d/docker.list > /dev/null
sudo apt update
sudo apt install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
```

インストールできたことを確認します。

```sh
docker --version
docker compose version
sudo docker run hello-world
```

## プレビューと添付本文の検索を起動する

リポジトリのルートから起動します。Docker の操作には sudo を使い、文書変換には PHP の実行ユーザーを使います。PHP-FPM のユーザー指定や既存環境の復旧手順は[インストール手順](../../README.md#インストール手順)を参照してください。

```sh
sudo apt install python3-venv acl
sudo ./deployments/onlyoffice/start.sh
```
