# UbuntuでのDocker EngineとComposeの導入

OfficeプレビューはDocker EngineとDocker Compose v2を使います。Ubuntu 26.04で、Laravelを実行するユーザーにDockerを使わせる手順です。Ubuntu以外の環境では、[Docker公式のインストール手順](https://docs.docker.com/engine/install/)を参照してください。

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

## Laravelを実行するユーザーからDockerを使う

Officeプレビューの起動スクリプトは `docker compose` を実行するため、Laravelと同じユーザーにDockerデーモンへのアクセス権が必要です。次のコマンドでユーザーを `docker` グループに追加します。

```sh
sudo usermod -aG docker "$USER"
```

いったんログアウトして再ログインした後、権限を確認します。

```sh
docker run hello-world
docker compose version
```

> **注意:** `docker` グループのメンバーには実質的にroot相当の権限が付与されます。信頼できるユーザーだけを追加してください。グループ権限を付与しない場合は、Docker公式ドキュメントの[Rootless mode](https://docs.docker.com/engine/security/rootless/)を検討してください。

準備ができたら、リポジトリのルートからLaravelを実行するユーザーで起動します。

```sh
./deployments/onlyoffice/start.sh
```
