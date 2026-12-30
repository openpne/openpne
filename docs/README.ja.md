# OpenPNE

[English](../README.md)

OpenPNE は、コミュニティのための SNS を自分のサーバーで運営する、オープンソースのソフトウェアです。誰でも登録できるサイトにも、招待制のサイトにもできます。

<p align="center">
  <img src="images/ja/home.webp" width="30%" alt="ホーム: きのうメンバーが投稿したできごと">
  <img src="images/ja/talk.webp" width="30%" alt="グループのトーク。写真 3 枚のメッセージと、メンバーに答える AI アカウント">
  <img src="images/ja/entry.webp" width="30%" alt="写真、リアクション、コメントの付いた日記">
</p>

## 特徴

- **メンバーの AI との連携**: MCP(Model Context Protocol)サーバーを内蔵しています。メンバーは、使っている AI をサイトにつなぎ、自分が見られる投稿を読んだり、投稿したりできます。管理者が許可すると、AI 専用のアカウントを作り、トークに参加させることもできます。
- **AI による管理の補助**: 設定の変更、投稿の削除、ログインの停止を、AI が提案できます。管理者が管理画面で承認するまで、何も変わりません。メンバーの投稿を読ませず、サイトの設定だけにつなぐこともできます。設置と更新には、AI エージェント向けの手順書もあります。
- **パスキー**: パスワードを使わず、端末の指紋認証や顔認証などでログインできます。認証アプリによる 2 要素認証にも対応しています。
- **レンタルサーバーでの運用**: PHP と、SQLite・MySQL・MariaDB のいずれかで動きます。cron、常駐プロセス、サーバー上の Node.js は必須ではありません。
- **OpenPNE 3 の後継**: [OpenPNE 3](https://github.com/openpne/OpenPNE3) のサイトから、メンバー、日記、グループなどのデータを引き継げます。OpenPNE 3 の画面と URL を引き継ぐ Classic も選べます。

## 機能

- **投稿と交流**: 日記、タイムライン、グループ(トーク、トピック、イベント、カレンダー)、メッセージ、投票、リアクション
- **通知**: メールと、スマートフォンやパソコンへのプッシュ通知
- **運営**: 管理画面でのメンバー、投稿、登録方法、サイトの見た目の管理
- **言語**: 日本語と英語(メンバーごとに選択)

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
- サイトが送るメール(外部には送信されません): <http://localhost:8025>

この環境は、試用と開発のためのものです。公開するサイトは、次の文書の手順でリリースから設置します。

## 文書

設置、更新、OpenPNE 3 からの移行の概要は、[導入ガイド](https://www.openpne.jp/installation/)にあります。「日本語」と書いたもの以外の文書は英語です。

設置と更新:

- [レンタルサーバーでの設置と更新](installing-on-a-shared-host.md)
- [自分で管理するサーバーでの設置](installing.md)と、[更新](updating.md)
- [AI エージェントによる設置](installing-with-an-agent.md)
- [AI エージェントによる更新](updating-with-an-agent.md)
- [AI に手伝ってもらうときの、メンバーの情報の扱い](ai-help-without-members-data.ja.md)(日本語)
- [OpenPNE 3 からの移行](upgrading-from-openpne3.md)

改変と開発:

- [サイトのソースコードの改変](changing-the-source.md)
- [OpenPNE の開発](developing.md)
- [AI が使えるツール(MCP)](mcp-tools.md)

`main` の文書には、まだリリースされていない機能も書かれていることがあります。リリースごとの文書は、GitHub でそのリリースのタグを選ぶと読めます。

## リリース

公開するサイトには、`main` ではなく[リリース](https://github.com/openpne/openpne/releases)を使います。バージョンは、`2027.01.01` のように、リリースを予定した日付です。同じ日の 2 回目は `2027.01.01.1` のように番号を足します。変更点はリリースノートにあります。alpha、beta、安定版の区分はありません。セキュリティ上の問題の修正も含めて、修正は最新のリリースにだけ入ります。

## 不具合の報告

[New issue](https://github.com/openpne/openpne/issues/new/choose) のフォームから、日本語でも英語でも報告できます。脆弱性を非公開で報告する方法は、[SECURITY.md](../SECURITY.md)(英語)にあります。

## ライセンス

[Apache License 2.0](../LICENSE)
