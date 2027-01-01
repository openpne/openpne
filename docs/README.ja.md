# OpenPNE

[English](../README.md)

OpenPNE は、自分たちの SNS サイトを運営するためのオープンソースソフトウェアです。地域、サークル、会社、ファンの集まりなど、コミュニティ専用の SNS を作れます。

<p align="center">
  <img src="images/ja/home.webp" width="30%" alt="ホーム: きのうメンバーが投稿したできごと">
  <img src="images/ja/talk.webp" width="30%" alt="グループのトーク。写真 3 枚のメッセージと、メンバーに答える AI アカウント">
  <img src="images/ja/entry.webp" width="30%" alt="写真、リアクション、コメントの付いた日記">
</p>

## 特徴

- **トークや日記で交流**: グループのトークで会話したり、日記で近況を共有したりできます。
- **パスキーでログイン**: 指紋認証や顔認証でログインでき、パスワードを入力する必要がありません。
- **スマートフォン向けの画面**: トークや日記をスマートフォンに合わせた画面で使え、プッシュ通知にも対応しています。
- **AI との連携**: MCP に対応した AI から投稿を読み書きできます。設定の変更や投稿の削除を AI が提案し、管理者が承認して反映することもできます。
- **レンタルサーバーでも運用**: 自分で管理するサーバーのほか、[条件](installing-on-a-shared-host.md#what-the-host-needs)を満たすレンタルサーバーにも設置できます。

## 手元のマシンで試す

Git と Docker Compose を使います。

```bash
git clone https://github.com/openpne/openpne.git
cd openpne
bin/dev-up
docker compose exec app php artisan openpne:install
```

続けて、`you@example.com` を自分のメールアドレスに置き換えて実行します。

```bash
docker compose exec app php artisan openpne:admin:invite you@example.com
```

初回の `bin/dev-up` は数分かかることがあります。最後のコマンドが表示するリンクを開いて登録すると、最初のメンバー兼管理者になります。

- サイト: <http://localhost:8080>
- 管理画面: <http://localhost:8080/admin>
- サイトが送るメール: <http://localhost:8025>

メールは外部に送信されません。この環境は試用と開発のためのもので、公開用の構成ではありません。

## サーバーに設置する

公開するサイトには、[リリース](https://github.com/openpne/openpne/releases)を設置します。

- **必要なもの**: PHP 8.5 以上、SQLite・MySQL・MariaDB のいずれか、Web サーバーと HTTPS、サイト専用のドメインかサブドメイン
- **手順**: 概要は[導入ガイド](https://www.openpne.jp/installation/)に、手順書は下の「文書」にあります。

OpenPNE 3 のサイトからは、データを引き継いで移行できます([移行の手順](upgrading-from-openpne3.md)、英語)。

## 文書

設置、更新、OpenPNE 3 からの移行の概要は、[導入ガイド](https://www.openpne.jp/installation/)にあります。次の文書は、「日本語」と書いたもの以外は英語です。

設置と更新:

- [レンタルサーバーでの設置と更新](installing-on-a-shared-host.md)
- [自分で管理するサーバーでの設置](installing.md)と、[更新](updating.md)
- [コンテナでの設置と更新](installing-in-a-container.md)(Docker)
- [AI エージェントによる設置](installing-with-an-agent.md)
- [AI エージェントによる更新](updating-with-an-agent.md)
- [AI に手伝ってもらうときの、メンバーの情報の扱い](ai-help-without-members-data.ja.md)(日本語)
- [OpenPNE 3 からの移行](upgrading-from-openpne3.md)

改変と開発:

- [サイトのソースコードの改変](changing-the-source.md)
- [OpenPNE の開発](developing.md)
- [AI が使えるツール(MCP)](mcp-tools.md)

`main` の文書には、リリース前の機能も書かれていることがあります。リリースごとの文書は、GitHub でそのタグを選ぶと読めます。

## リリース

公開するサイトには、`main` ではなく[リリース](https://github.com/openpne/openpne/releases)を使います。変更点はリリースノートにあります。

- バージョン番号は、リリースの日付をもとに付けています。たとえば `2027.01.01` で、同じ日の 2 回目は `2027.01.01.1` です。
- セキュリティ上の問題も含めて、修正は最新のリリースにだけ入ります。

## 不具合の報告

[New issue](https://github.com/openpne/openpne/issues/new/choose) のフォームから、日本語でも英語でも報告できます。脆弱性を非公開で報告する方法は、[SECURITY.md](../SECURITY.md)(英語)にあります。

## ライセンス

[Apache License 2.0](../LICENSE)
