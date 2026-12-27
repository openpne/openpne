# OpenPNE

[English](../README.md)(この文書は英語版の日本語訳です。内容が食い違う場合は、英語版が正です)

OpenPNE は、自分たちの SNS サイトを運営するためのオープンソースソフトウェアです。地域、サークル、会社、ファンの集まりなど、コミュニティ専用の SNS を、自分で管理するサーバーに構築できます。誰でも参加できるサイトにも、招待制のサイトにもできます。

<p align="center">
  <img src="images/ja/home.webp" width="30%" alt="ホーム: きのうメンバーが投稿したできごと">
  <img src="images/ja/talk.webp" width="30%" alt="グループのトーク。写真 3 枚のメッセージと、メンバーに答える AI アカウント">
  <img src="images/ja/entry.webp" width="30%" alt="写真、リアクション、コメントの付いた日記">
</p>

上の画像に出てくる人と投稿は、すべて架空のものです([docs/images](images/README.md))。

[OpenPNE 3](https://github.com/openpne/OpenPNE3) の後継として、Laravel 13 で作り直したものです。

## 機能一覧

- **メンバー**: プロフィール、フレンド、メッセージ、通知。
- **日記**: 写真、コメント、リアクションを付けられます。公開範囲は日記ごとに選べます。
- **グループ**: チャットのための「トーク」、じっくり話すための「トピック」、参加を募る「イベント」。
- 短い投稿のための**タイムライン**と、サイトであったことをまとめて見られる**ホーム**。
- スマホやパソコンのブラウザに届く**プッシュ通知**。アプリをインストールする必要はありません。
- **2 つの見た目**: スマホを基準に作った Modern と、OpenPNE 3 のサイトの画面・URL・テーマを引き継ぐ Classic。
- **管理画面**: メンバー、投稿、登録の受け付け方、サイトの見た目。
- **ログイン**: パスワード、2 要素認証、パスキー。
- **日本語と英語**: メンバーごとに選べます。
- **AI クライアント**が MCP(Model Context Protocol)サーバーを通して、メンバーとして、またはメンバーが持つ AI アカウントとして読み書きできます。
- **OpenPNE 3 からのアップグレード**: メンバー、日記、グループなどのデータを引き継げます([docs/upgrading-from-openpne3.md](upgrading-from-openpne3.md)、英語)。

## インストール

OpenPNE をインストールする方法は、用途によって 2 つあります。

- **お試し・開発用**: Docker Compose を使って、手元のマシンで起動します。
- **本番用**: タグの付いたリリースを、サーバーにインストールします。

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

実際に運営するサイトには、`main` ブランチではなく、タグの付いたリリース(`vYYYY.MM.DD`、[Releases](https://github.com/openpne/openpne/releases))をインストールします。`main` ブランチは開発用で、変更を取り込むたびに内容が変わります。

ここから開く手順書は `main` ブランチのもので、まだリリースされていない機能が書かれていることがあります。各リリースの手順書は、そのリリースの `docs/` に入っています。GitHub では、`main` の代わりにリリースのタグを選ぶと読めます。

サーバーへのインストール方法は [docs/installing.md](installing.md)(英語)にあります。必要なものは、PHP 8.5 か 8.6、SQLite・MySQL・MariaDB のいずれか、Web サーバー、キューのジョブを実行する手段です。サイトには専用のホスト名が要ります(`sns.example.com` のようなサブドメインでも構いません)。`https://example.com/sns/` のようなパスの下では、Modern の画面が動きません。リリースにアーカイブが付いていれば、サーバーに Composer や Node.js がなくてもインストールできます。アーカイブが付いていないリリースや、独自の変更を加えるサイトは、タグからインストールします。その場合は、両方が必要です。次のリリースへの更新手順は [docs/updating.md](updating.md)(英語)にあります。ソースコードを改変したサイトも含めて、更新は AI エージェント(頼まれた作業を、コマンドを実行しながら進める AI)に任せられます([docs/updating-with-an-agent.md](updating-with-an-agent.md)、英語)。ただし、サーバーで動く AI は、メンバーの情報も読めます。メンバーの情報を見せずに AI に手伝ってもらう方法は、[docs/ai-help-without-members-data.ja.md](ai-help-without-members-data.ja.md) にあります。

SSH でログインでき、Web サーバーはホストが管理する共用のレンタルサーバーには、[docs/installing-on-a-shared-host.md](installing-on-a-shared-host.md)(英語)の短い手順があります。コマンドが設定を質問し、その答えでサイトをセットアップします。更新の手順も同じ文書にあります。

バージョンは、`2027.01.01` のように、リリースを予定した日付です。同じ日にもう一度リリースするときは、`2027.01.01.1` のように番号を足します。日付が後のものほど新しいリリースです。変更の大きさは番号からは分からないので、リリースノートで確認してください。2027 年より前のリリースは `4.0.0-alpha.1` から `4.0.0-alpha.6` です。

OpenPNE は開発を続けています。alpha、beta、安定版のような区分はなく、リリースは 1 つの系列です。更新すると動作が変わることがあるので、先にリリースノートを読み、バックアップを取ってください。セキュリティ上の問題の修正も含めて、修正は一番新しいリリースにだけ入ります。

## OpenPNE 3 からのアップグレード

[docs/upgrading-from-openpne3.md](upgrading-from-openpne3.md)(英語)の手順で、OpenPNE 3 のサイトのデータを、新しくインストールした OpenPNE に引き継げます。対象は、メンバーとプロフィール、日記、グループ(OpenPNE 3 のコミュニティ)、メッセージ、ファイル、サイトの設定です。OpenPNE 3 のサイトを動かしたまま、ダンプを使ってリハーサルを行い、切り替えのときにもう一度実行します。引き継がれないデータは、手順書に書かれています。

## 開発

上の Docker Compose の環境は、開発環境でもあります。日常のコマンド、環境についての注意、Docker を使わずに開発する方法は、[docs/developing.md](developing.md)(英語)にあります。

## 不具合の報告

インストールや更新ができないときと、動いているサイトで不具合を見つけたときは、それぞれ [New issue](https://github.com/openpne/openpne/issues/new/choose) にフォームがあります(フォームの項目は英語です)。日本語での報告も、英語での報告と同じように歓迎します。

## セキュリティ

サイトを安全に運用するための要点は、[Keep the site safe](installing.md#keep-the-site-safe)(英語)にまとめています。

脆弱性を見つけたときは、[SECURITY.md](../SECURITY.md)(英語)の方法で、非公開で報告してください。

## ライセンス

Apache License 2.0([LICENSE](../LICENSE))
