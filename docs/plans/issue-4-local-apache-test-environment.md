# Issue #4 実装計画: Add local Apache test environment

> 関連: [Issue #4 Add local Apache test environment](https://github.com/tomhat/dev-access-manager/issues/4), `README.md`, `docs/design.md`, `CLAUDE.md`
> ステータス: 計画（未着手 / コード未変更）

## 1. 位置づけ

このプロジェクトの中核価値は **安全な `.htaccess` allowlist 生成**（Issue #3 / `HtaccessWriter`）。
しかし `.htaccess` は **Apache が実際に評価して初めて意味を持つ**設定であり、PHP ビルトインサーバ
（`php -S`）は `.htaccess` を一切解釈しない。つまり現状、生成物が「本物の Apache で意図どおり
allow / deny に効くか」を検証する手段がない。

本 Issue は、その検証を **ローカルで 1 コマンド**でできる Docker ベースの Apache 環境を用意する。

> 重要な前提（Issue #4 Acceptance Criteria）:
> この環境は **任意（optional）の統合テスト環境**であり、単体テスト（PHPUnit）を実行するための
> 必須要件にはしない。Docker が無くても `composer test` は従来どおり通ること（§7 / §9）。

## 2. スコープ（Issue #4 チェックリストとの対応）

| Issue 要件 | 実装方針 |
|---|---|
| Use Docker Compose | リポジトリ直下に `docker-compose.yml` を置く |
| Use a PHP Apache image | `php:8.3-apache`（Debian + mod_php 同梱）を採用（§3.1） |
| Enable `.htaccess` | docroot ディレクトリに対し `AllowOverride All` を有効化（§3.2） |
| Enable `AllowOverride All` | カスタム Apache conf をイメージに投入して設定（§3.2） |
| Mount project files | `./` をコンテナにバインドマウント、docroot は `public/`（§3.3） |
| Expose local port `8080` | `ports: "8080:80"`（§3.4） |
| Document how to run | README に「ローカル Apache 検証環境」節を追加（§6 / §7） |

### Acceptance Criteria との対応

- 1 コマンドで起動 → `docker compose up` のみ（§3.4）。
- `.htaccess` が実際に評価される → 403/200 トグルで確認（§5.1）。
- コントリビュータ向けに文書化 → README + 本計画（§6）。
- 単体テストを必須化しない → Docker は別レーン、`composer test` から独立（§7）。

## 3. 確定方針 / 検討事項（Issue で挙げられた論点）

### 3.1 `php:8.x-apache` イメージを使うか → 採用する

- **採用**: `php:8.3-apache`（公式 PHP イメージの Apache バリアント、Debian ベース、`mod_php` 同梱）。
  - 単体イメージで Apache + PHP が完結し、Compose が 1 サービスで済む（共有ホスティングの簡素さに合致）。
  - `a2enmod` / `a2enconf` などの Debian ヘルパが使え、`AllowOverride` 切替が容易。
  - タグは `8.3`（composer の `php: >=8.1` を満たす安定版）。`8.x` をピン留めし、`latest` は使わない
    （再現性のため）。将来 PHP 別バージョンで確認したくなったら `build.args` でタグを切替可能にする。
- **不採用案**: `httpd`（Apache 単体）+ PHP-FPM の 2 コンテナ構成。
  - メリットは本番に近い構成だが、本 Issue の目的は「`.htaccess` の挙動確認」であり過剰。
  - CLAUDE.md「stay simple / minimal dependencies / shared hosting friendly」に反するため見送り。
    多くの共有ホスティングは mod_php 同等の構成であり、`php:8.3-apache` の方がむしろ近い。

### 3.2 `AllowOverride All` をどう有効化するか

公式 `php:apache` の既定 vhost（`/etc/apache2/sites-available/000-default.conf`）と
`apache2.conf` では、`/var/www/` ディレクトリに対し `AllowOverride None` になっている。
このままでは docroot に置いた `.htaccess` が **無視される**ため、明示的に有効化する。

- **採用方式**: 小さな **Dockerfile** で専用 Apache conf を投入する。
  - `docker/apache/dev-access-manager.conf`（リポジトリ管理）に以下を定義:
    - `DocumentRoot /var/www/html/public`
    - 当該ディレクトリへの `<Directory>` ブロックで `AllowOverride All` と `Require all granted`
      （アクセス制御自体は被検証対象の `.htaccess` 側に委ねる）。
  - Dockerfile で当該 conf を `a2enconf`（または `sites-available` 差し替え + `a2ensite`）して有効化。
  - 併せて `RewriteEngine` 等を試す可能性に備え `a2enmod rewrite`（任意）。
- **代替案と不採用理由**:
  - `command:` で `sed` して `apache2.conf` を書き換える → 起動コマンドが読みづらく壊れやすい。Dockerfile に conf を置く方が宣言的。
  - Compose の `volumes` で conf を上書きマウント → Dockerfile なしで済むが、`a2enmod` 等の前処理を
    Compose だけでは表現しづらい。**Dockerfile 方式**を主、conf はホスト側でレビュー可能なファイルとして管理する。

> 注: 本番（共有ホスティング）で `AllowOverride All` が有効とは限らない。検証環境では `.htaccess` を
> 評価させるため意図的に `All` にするが、**本番前提ではない**旨を README に明記する（§9）。

### 3.3 `public/` を DocumentRoot にするか → する（ただし現状 `public/` は未作成）

- **方針**: DocumentRoot は `public/` にする。
  - CLAUDE.md の Expected Architecture が `public/index.php` を将来コンポーネントとして挙げており、
    docroot 分離（公開ディレクトリと `src/` / `data/` の分離）はセキュリティ上も望ましい
    （`src/` や `*.jsonl` を Web 公開しない）。
  - **現状の課題**: リポジトリにはまだ `public/` が無い（Issue #1 の `public/index.php` は未実装）。
    本 Issue で検証を成立させるため、**最小限の `public/`** を用意する:
    - `public/index.php`: 動作確認用の最小ページ（例: `phpinfo()` か "dev-access-manager apache OK" を出力）。
      Issue #1 の本実装が来たら置き換わる暫定物である旨をコメントで明記。
    - `public/.htaccess`: **検証用フィクスチャ**。実データではないので Git 管理してよいが、
      `HtaccessWriter` の生成物（実 allowlist）とは明確に区別する（§5 / §9）。
  - これにより「`HtaccessWriter` が生成した `.htaccess` を `public/` に置く → Apache が評価する」
    という **生成 → 実評価のエンドツーエンド**確認が同じ docroot 上で可能になる。
- **代替案**: docroot をリポジトリ直下（`./`）にする → `src/`・`vendor/`・`*.jsonl` が Web 公開され
  危険。採用しない。

### 3.4 1 コマンド起動 / ポート公開

- `docker compose up`（必要なら `-d`）のみで起動できることを Acceptance Criteria とする。
- `ports: "8080:80"` でホスト `http://localhost:8080/` に公開。
- `volumes: ./:/var/www/html`（バインドマウント）で、ホスト側のコード / `.htaccess` 変更が
  再ビルドなしで即反映される（編集 → ブラウザ再読込で確認できる開発ループ）。
  - ただし Dockerfile で投入する Apache conf はイメージ側に焼くので、conf 変更時のみ再ビルドが必要。

## 4. 成果物（ファイル構成案）

```
docker-compose.yml                         // Compose 定義（apache サービス 1 つ）
docker/apache/Dockerfile                   // php:8.3-apache ベース + conf 投入 + AllowOverride 有効化
docker/apache/dev-access-manager.conf      // DocumentRoot=public, AllowOverride All の vhost/conf
public/index.php                           // 動作確認用の最小ページ（Issue #1 で置換予定の暫定物）
public/.htaccess                           // ※扱いは §5 / §9 で決定（フィクスチャ or gitignore）
scripts/apache-smoke-test.sh              // 任意: 403/200 トグルの自動スモークテスト（§5.1）
README.md                                  // 「ローカル Apache 検証環境」節を追記
docs/design.md                             // 検証環境の位置づけを 1 段落追記
```

> このうち PHP ロジック（`src/`）には**変更を加えない**。本 Issue はインフラ + ドキュメント + 暫定 docroot に限定する。

## 5. テスト方針（`.htaccess` が「実際に評価される」ことの確認）

単に 200 が返るだけでは「`.htaccess` が読まれた」証明にならない（`AllowOverride None` でも 200 は返る）。
**`.htaccess` の有無 / 内容で挙動が変わること**を見せる必要がある。

### 5.1 確実な検証: deny / allow トグル（推奨・自動化可）

`.htaccess` が **評価されている / されていない**を最も確実に切り分ける方法:

1. `public/.htaccess` に `Require all denied`（または BEGIN/END マーカー内に同等）を置く
   → `curl -s -o /dev/null -w "%{http_code}" http://localhost:8080/` が **403** を返せば、
   Apache が `.htaccess` を確実に読んでいる証拠（`AllowOverride None` なら 403 にならない）。
2. `.htaccess` を `Require all granted` に差し替える → **200** に変わる。
3. この 403 ⇄ 200 のトグルを `scripts/apache-smoke-test.sh` で自動化し、
   両方が期待どおりなら「`.htaccess` 評価が効いている」と判定する。

これは `HtaccessWriter` の「0 件 → `Require all denied`（全拒否）」「IP あり → allow」という
仕様（README / Issue #3）と直接対応するため、**生成ロジックの実挙動確認**にもなる。

### 5.2 IP allowlist の実挙動確認（注意点あり → §8 リスク）

`Require ip <addr>` の **IP 一致**まで確認したい場合、Apache から見える送信元 IP は
`localhost` ではなく **Docker ネットワークのゲートウェイ IP**（例: `172.x.0.1`）になる点に注意。

- 手順案:
  1. コンテナ内の Apache ログ、または一時的に `Require all denied` 下で 403 ページの
     `REMOTE_ADDR` を確認し、実際にコンテナが見ている送信元 IP を特定する。
  2. その IP を `HtaccessWriter` でエントリ登録 → `public/.htaccess` を生成 → 200 になることを確認。
  3. 登録 IP を別 IP に変える → 403 になることを確認（allowlist が効いている証明）。
- この手順は環境依存（ゲートウェイ IP）なので **手動 / ドキュメント化**にとどめ、CI 自動化はしない。
  自動スモークは §5.1 の deny/allow トグルで十分に「評価されていること」を担保する。

### 5.3 生成 → 評価のエンドツーエンド（任意・発展）

`HtaccessWriter::write()` で `public/.htaccess` を生成し、それを Apache が評価する一連を
コンテナ内 PHP（`docker compose exec`）から実行して確認する。Issue #3 の実装を実環境で裏取りする位置づけ。

## 6. ドキュメント方針

- **README**: 「ローカル Apache 検証環境（任意）」節を追加。
  - 前提（Docker / Docker Compose）、起動コマンド、アクセス URL、停止方法。
  - `.htaccess` が評価されることの確認手順（§5.1 のトグル）。
  - **これは任意であり、単体テストには不要**である旨を明記。
  - 本番が `AllowOverride All` とは限らない注意（§9）。
- **docs/design.md**: 「ビルトインサーバは `.htaccess` 非対応 → Apache 検証は別環境」という
  設計上の役割分担を 1 段落で追記。

## 7. 既存 PHPUnit テストと Docker Apache 検証の分離

| | 単体テスト（既存） | Apache 統合検証（本 Issue） |
|---|---|---|
| 実行 | `composer test` / `phpunit` | `docker compose up` + `scripts/apache-smoke-test.sh` |
| 依存 | PHP のみ（Docker 不要） | Docker / Docker Compose |
| 必須性 | **必須**（常に緑を保つ） | **任意**（環境がある人だけ） |
| 対象 | `HtaccessWriter` 等のロジック（純粋関数・I/O 単体） | 生成物を **本物の Apache が解釈**する挙動 |
| CI | 回す | 既定では回さない（将来オプションで追加可） |

- **`composer test` / `phpunit.xml` は変更しない**。Docker 検証を `phpunit` の依存にしない。
- スモークテストは独立スクリプト（`scripts/apache-smoke-test.sh`）として提供し、
  PHPUnit のスイートには組み込まない（CLAUDE.md「環境を必須化しない」「simple」に合致）。
- 役割分担: 単体テストが**生成される文字列の正しさ**を保証し、Apache 検証が
  **その文字列が実 Apache で意図どおり効くか**を保証する（補完関係）。

## 8. タスク分解（小さくレビュー可能な単位）

1. `docker/apache/dev-access-manager.conf` 作成（DocumentRoot=public, `AllowOverride All`, `Require all granted`）。
2. `docker/apache/Dockerfile` 作成（`php:8.3-apache` ベース、conf 投入 + 有効化、必要なら `a2enmod rewrite`）。
3. `docker-compose.yml` 作成（build 指定、`8080:80`、`./:/var/www/html` マウント）。
4. 暫定 `public/index.php` 作成（動作確認用、Issue #1 で置換予定のコメント付き）。
5. `.htaccess` フィクスチャ方針の確定（§9）と `public/.htaccess`（または gitignore）整備。
6. `scripts/apache-smoke-test.sh` 作成（403⇄200 トグルの自動確認）。
7. README / `docs/design.md` に手順と「任意・本番非前提」注意を追記。
8. 手元で `docker compose up` → スモークテスト緑を確認し、`composer test` が従来どおり緑であることも確認。

各ステップ後に「壊していないか」を確認。特に 4・5 で `public/` 追加が既存 `.gitignore` /
PHPUnit に影響しないことを点検する。

## 9. リスク / 既知の制約（実装前に確認すべき点）

- **送信元 IP がゲートウェイになる（最重要・§5.2）**: Docker 経由だと Apache が見る `REMOTE_ADDR` は
  `127.0.0.1` ではなくブリッジネットワークのゲートウェイ IP。`Require ip` の一致確認は
  この前提で行う必要があり、CI 自動化はせず手動手順として文書化する。deny/allow トグル（§5.1）は
  この問題の影響を受けないので、自動スモークはそちらで担保する。
- **`AllowOverride All` は検証用の意図的設定**: 本番（共有ホスティング）が `All` とは限らず、
  `.htaccess` 自体が禁止/無視される環境もある。README に「この環境は評価させるため意図的に有効化、
  本番前提ではない」と明記（CLAUDE.md「Server-specific assumptions unless documented」）。
- **`public/` がまだ存在しない**: 本 Issue で暫定作成する `public/index.php` は Issue #1 の本実装で
  置き換わる暫定物。責務が衝突しないようコメントで明示し、本 Issue では最小限にとどめる。
- **生成 `.htaccess` と検証フィクスチャの混同**: `public/.htaccess` を Git 管理すると、誤って
  `HtaccessWriter` の実生成物（実 allowlist = 実アクセスデータに近い）をコミットする恐れがある。
  方針を 1 つに決める:
  - 案A: `public/.htaccess` は**評価確認用フィクスチャ**として管理し、`HtaccessWriter` の出力先は
    別パス（例 `public/.htaccess` を生成対象にするなら .gitignore 追加）にする。
  - 案B: `public/.htaccess` を `.gitignore` に追加し、検証時にスクリプト / 手順で都度生成する。
  - **推奨は案B**（実生成物を絶対にコミットしない安全側、CLAUDE.md「Never commit real access data」に合致）。
    ただし「最低限のフィクスチャすら無いと初回検証が回しにくい」ため、サンプルは
    `public/.htaccess.example` のような **example 拡張子**で同梱し、`.htaccess` 本体は gitignore する。
- **`.gitignore` の現行ルール**: `*.jsonl` と `/data/` は無視済み。`public/` 追加に伴い
  `public/.htaccess` の扱い（上記）を `.gitignore` に追記する必要がある。
- **Docker 未導入の開発者**: 本環境は任意。Docker 無しでも `composer test`（単体）と
  `php -S`（UI 確認）で開発できる旨を README に残す。
- **ポート 8080 競合**: 既に 8080 を使っている場合の回避（Compose の `ports` 変更）を一言記載。
- **権限 / 書き込み**: バインドマウント上で PHP（`www-data`）が `public/.htaccess` を生成する場合、
  ホスト側ファイル所有者と UID 不一致で書込権限の問題が出ることがある。生成検証（§5.3）を行う場合のみ
  関係するため、必要時に対処（マウント権限 / `user:` 指定）する旨をメモ。

## 10. 将来拡張（本 Issue では未実装）

- **Apache 2.2 構成の検証**: Issue #3 計画にある 2.2 系 `Allow from` レンダラを実装した際、
  別イメージ / 別 conf で 2.2 挙動も確認できるよう Compose に第 2 サービスを足す案。
- **CI への組み込み**: GitHub Actions で Docker サービスを起動し §5.1 のスモークを回す
  オプショナルジョブ（単体テストとは別ジョブ、必須にしない）。
- **`docker compose exec` での E2E**: `HtaccessWriter` 生成 → Apache 評価 → HTTP ステータス確認までを
  1 スクリプトで通す統合テスト（§5.3 の自動化）。
