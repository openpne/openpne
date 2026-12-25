# OpenPNE

[English](README.md)(この文書は英語版の日本語訳です。内容が食い違う場合は、英語版が正です)

OpenPNE は、自分たちの SNS サイトを運営するためのオープンソースソフトウェアです。地域、サークル、会社、ファンの集まりなど、コミュニティ専用の SNS を、自分で管理するサーバーに構築できます。誰でも参加できるサイトにも、招待制のサイトにもできます。

<p align="center">
  <img src="docs/images/ja/home.webp" width="30%" alt="ホーム: きのうメンバーが投稿したできごと">
  <img src="docs/images/ja/talk.webp" width="30%" alt="グループのトーク。写真 3 枚のメッセージと、メンバーに答える AI アカウント">
  <img src="docs/images/ja/entry.webp" width="30%" alt="写真、リアクション、コメントの付いた日記">
</p>

上の画像に出てくる人と投稿は、すべて架空のものです([docs/images](docs/images/README.md))。

[OpenPNE 3](https://github.com/openpne/OpenPNE3) の後継として、Laravel 13 で作り直したものです。

## できること

**作れる SNS**

- **グループ**: 写真、スタンプ、投票も送れるチャットの「トーク」、じっくり話すための「トピック」、参加を募る「イベント」。イベントはカレンダーに追加できます。
- **日記**: 写真、コメント、リアクションを付けられます。公開範囲は日記ごとに選べます。
- サイトであったことをまとめて見られる**ホーム**と、短い投稿のための**タイムライン**。
- **プロフィール、フレンド、メッセージ**と、見られる範囲の投稿を探せる**検索**。
- スマホやパソコンのブラウザに届く**プッシュ通知**。アプリをインストールする必要はありません。
- **日本語と英語**: 使う人ごとに選べます。

**運営する人が決められること**

- **誰が参加できるか**: 誰でも参加できるようにも、招待制にもできます。
- **サイトの見た目**: ロゴ、色、ホームの並び順を、プレビューを見ながら決められます。
- **投稿への対応**: 投稿を読んで削除したり、投稿した人のログインを止めたりできます。
- **使う機能**: 日記、グループ、タイムラインなどを、機能ごとにオフにできます。
- **ログイン**: パスワード、2 要素認証、パスキーに対応しています。

<p align="center">
  <img src="docs/images/ja/event.webp" width="26%" alt="グループのイベント。日時、場所、参加人数と、飲みものを決める投票">
  <img src="docs/images/ja/admin.webp" width="66%" alt="管理画面。ホームのプレビューを見ながら、サイトの色とロゴを選ぶ">
</p>

**AI クライアントからの利用**

- MCP(Model Context Protocol)サーバーを通して、読む、投稿する、コメントする、検索するといった操作ができます。SNS に登録した人が自分の代わりに使うことも、AI 用のアカウントを持たせることもできます([docs/mcp-tools.md](docs/mcp-tools.md)、英語)。

**OpenPNE 3 のサイトからの移行**

- メンバー、日記、グループなどのデータを引き継ぐ**アップグレード**([下の説明](#openpne-3-からのアップグレード))。
- 見た目は 2 つあります。**Classic** は、OpenPNE 3 のサイトの画面・URL・テーマを引き継ぎます。**Modern** は、上の画像の画面で、スマホを基準に作りました。

<p align="center">
  <img src="docs/images/ja/classic.webp" width="66%" alt="Classic のホーム。OpenPNE 3 と同じ画面の構成">
</p>

## インストール

| したいこと | 方法 | 必要なもの |
|---|---|---|
| 手元のマシンで試す、開発する | [Docker Compose](#お試し開発用docker-compose) | Git と Docker |
| 共用のレンタルサーバーでサイトを運営する | [リリース](#本番用リリース)を置き、コマンドの質問に答えて設定する | SSH と PHP 8.5 か 8.6。cron と Node.js は不要 |
| 自分で管理するサーバーでサイトを運営する | [リリース](#本番用リリース) | PHP 8.5 か 8.6、Web サーバー、SQLite・MySQL・MariaDB のいずれか |

### お試し・開発用(Docker Compose)

Docker Compose が使える環境で、次のコマンドを実行します。

```bash
git clone https://github.com/openpne/openpne.git && cd openpne
bin/dev-up                                                           # http://localhost:8080
docker compose exec app php artisan openpne:install                  # テーブルと、新しいサイトの初期データ
docker compose exec app php artisan openpne:admin:invite you@example.com
```

初回の `bin/dev-up` は、イメージをビルドするため、数分かかることがあります。

最後のコマンドを実行すると、登録用のリンクが表示されます。リンクを開いて名前とパスワードを決めると、サイトの最初のメンバー兼管理者として登録され、管理画面(`/admin`)が開きます。日記を書いたり、グループを作ったりもできます。ほかの人は `openpne:member:invite` で招待できます。管理画面の「メンバー招待」からも招待できます。その招待メールは、実際のメールボックスではなく <http://localhost:8025> に届きます。

この環境は、OpenPNE の試用と開発のためのものです(データは clone したディレクトリ内の SQLite ファイルに保存され、フロントエンドは開発サーバーから配信されます)。実際に運営するサイトには、次の本番用の方法を使います。

### 本番用(リリース)

実際に運営するサイトには、`main` ブランチではなく、タグの付いたリリース(`v4.0.0-alpha.N`、[Releases](https://github.com/openpne/openpne/releases))をインストールします。`main` ブランチは開発用で、変更を取り込むたびに内容が変わります。

ここから開く手順書は `main` ブランチのもので、まだリリースされていない機能が書かれていることがあります。各リリースの手順書は、そのリリースの `docs/` に入っています。GitHub では、`main` の代わりにリリースのタグを選ぶと読めます。

サーバーへのインストール方法は [docs/installing.md](docs/installing.md)(英語)にあります。必要なものは、PHP 8.5 か 8.6、SQLite・MySQL・MariaDB のいずれか、Web サーバー、キューのジョブを実行する手段です。サイトには専用のホスト名が要ります(`sns.example.com` のようなサブドメインでも構いません)。`https://example.com/sns/` のようなパスの下では、Modern の画面が動きません。リリースにアーカイブが付いていれば、サーバーに Composer や Node.js がなくてもインストールできます。アーカイブが付いていないリリースや、独自の変更を加えるサイトは、タグからインストールします。その場合は、両方が必要です。次のリリースへの更新手順は [docs/updating.md](docs/updating.md)(英語)にあります。ソースコードを改変したサイトも含めて、更新は AI エージェントに任せられます([docs/updating-with-an-agent.md](docs/updating-with-an-agent.md)、英語)。

SSH でログインでき、Web サーバーはホストが管理する共用のレンタルサーバーには、[docs/installing-on-a-shared-host.md](docs/installing-on-a-shared-host.md)(英語)の短い手順があります。コマンドが設定を質問し、その答えでサイトをセットアップします。更新の手順も同じ文書にあります。

バージョンに `-alpha` が付いている間は、互換性を保つ手段なしに、動作や保存データが変わることがあります。修正は新しいリリースとして公開し、以前の alpha には適用しません。

## OpenPNE 3 からのアップグレード

[docs/upgrading-from-openpne3.md](docs/upgrading-from-openpne3.md)(英語)の手順で、OpenPNE 3 のサイトのデータを、新しくインストールした OpenPNE に引き継げます。対象は、メンバーとプロフィール、日記、グループ(OpenPNE 3 のコミュニティ)、メッセージ、ファイル、サイトの設定です。OpenPNE 3 のサイトを動かしたまま、ダンプを使ってリハーサルを行い、切り替えのときにもう一度実行します。引き継がれないデータは、手順書に書かれています。

## 開発

上の Docker Compose の環境は、開発環境でもあります。日常のコマンド、環境についての注意、Docker を使わずに開発する方法は、[docs/developing.md](docs/developing.md)(英語)にあります。

## 不具合の報告

インストールや更新ができないときと、動いているサイトで不具合を見つけたときは、それぞれ [New issue](https://github.com/openpne/openpne/issues/new/choose) にフォームがあります(フォームの項目は英語です)。日本語での報告も、英語での報告と同じように歓迎します。

## セキュリティ

サイトを安全に運用するための要点は、[Keep the site safe](docs/installing.md#keep-the-site-safe)(英語)にまとめています。

脆弱性を見つけたときは、[SECURITY.md](SECURITY.md)(英語)の方法で、非公開で報告してください。

## ライセンス

Apache License 2.0([LICENSE](LICENSE))
