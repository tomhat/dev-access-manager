# Issue #3 実装計画: .htaccess Generator

> 関連: [Issue #3 .htaccess Generator](https://github.com/tomhat/dev-access-manager/issues/3), `README.md`, `docs/design.md`, `CLAUDE.md`
> ステータス: 計画（未着手 / コード未変更）

## 1. 位置づけ

CLAUDE.md のアーキテクチャでいう `HtaccessWriter` コンポーネントを実装する。

有効なアクセスエントリ（IP と有効期限）から **Apache 2.4 互換の allowlist ルール** を生成し、
既存 `.htaccess` の無関係な記述を壊さずに、マーカーで囲んだブロックだけを安全に更新する。

> CLAUDE.md Security Rules:
> 「Do not overwrite unrelated `.htaccess` content / Use marker-based updates /
> Exclude expired entries / Validate IP addresses / Use file locking / Prefer atomic writes /
> Never destructive writes to `.htaccess`」
> 本 Issue はこの方針を直接体現する、最もセキュリティ感度の高いコンポーネント。

## 2. スコープ（Issue #3 チェックリストとの対応）

| Issue 要件 | 実装方針 |
|---|---|
| Load active access entries | エントリ列（`ip` / `expires_at`）を入力として受け取る |
| Exclude expired entries | `expires_at` が現在時刻以前のエントリを除外 |
| Generate Apache 2.4 compatible rules | `Require ip <addr>` 形式を生成（`<RequireAny>` = OR で囲む） |
| Support multiple allowed IPs | 有効エントリごとに 1 行 `Require ip`、重複は排除 |
| Write generated rules to an output file | 対象 `.htaccess` のマーカーブロックを更新（アトミック書込） |
| Avoid overwriting unrelated content | マーカー外（BEGIN/END の外側）は完全保持 |
| Preview mode | 書き込まず生成結果文字列を返す `render()` を提供 |

## 3. 確定した方針

- **マーカー方式**: 以下の固定マーカーで囲んだブロックのみを生成 / 置換対象とする。
  マーカー外のテキストは一切変更しない。

  ```apache
  # BEGIN dev-access-manager
  <RequireAny>
      Require ip 1.2.3.4
      Require ip 5.6.7.8
  </RequireAny>
  # END dev-access-manager
  ```

  複数 IP は OR 条件にしたいので `<RequireAny>` を使う
  （`<RequireAll>` は全 IP 一致を要求し、単一クライアントでは誰も通れないため不可）。

  - 既存ファイルにマーカーが**ある**: BEGIN〜END の行範囲だけを差し替える。
  - 既存ファイルにマーカーが**ない**: ファイル末尾にブロックを追記する。
  - 既存ファイルが**無い**: マーカーブロックのみを内容として新規作成する。
  - BEGIN/END が壊れている（片方のみ / 順序逆 / 複数）場合: **例外を投げて書き込まない**
    （安全側。無関係な内容を壊すより中断を選ぶ）。

- **Apache バージョン**: Apache 2.4 系の `Require ip` のみを対象（Issue 明記）。
  2.2 系 `Allow from` 互換は本 Issue の対象外（将来課題として記載）。

- **入力の抽象化**: `HtaccessWriter` はストレージに直接依存させない。
  `ip` と `expires_at` を持つエントリの配列（または iterable）を入力に取り、
  有効期限フィルタと IP 検証だけを行う。
  これにより Issue #1（`AccessRepository`）未実装でも単体で実装・テスト可能にする。
  → 「§7 依存関係」参照。

- **IP 検証**: `filter_var($ip, FILTER_VALIDATE_IP)` で IPv4 / IPv6 を検証。
  CIDR 表記（`1.2.3.0/24`）は別途プレフィックス長を検証して許可する。
  無効な IP は**出力に含めず**、必要なら無効カウント / コールバックで通知（黙って捨てない）。

- **書き込み**: `JsonlStore::replaceAll()` と同じく
  「同一ディレクトリに temp ファイル → `rename()`」のアトミック置換 + `flock(LOCK_EX)`。

## 4. クラス設計 (`src/HtaccessWriter.php`)

| メソッド | 役割 |
|---|---|
| `__construct(string $htaccessPath, ?DateTimeImmutable $now = null)` | 対象 `.htaccess` パスを保持。`$now` 注入でテスト可能に |
| `render(iterable $entries): string` | 有効エントリから「マーカー込みブロック」文字列を生成（**プレビュー / 書き込みなし**） |
| `write(iterable $entries): void` | 既存ファイルを読み、マーカーブロックを置換 / 追記してアトミック書込 |
| `private filterActive(iterable $entries): array` | `expires_at` で期限切れ除外 + IP 検証 + 重複排除 |
| `private replaceBlock(string $existing, string $block): string` | マーカー範囲の差し替え / 追記ロジック（純粋関数、テストしやすい） |

補助定数:

- `const BEGIN_MARKER = '# BEGIN dev-access-manager';`
- `const END_MARKER = '# END dev-access-manager';`

### 設計上のポイント

- **`render` と `write` の分離**: プレビュー（Issue 要件）は `render` を呼ぶだけ。
  `write` は `render` の結果を既存ファイルにマージして書き込む。副作用の有無を明確に分ける。
- **`replaceBlock` を純粋関数に**: 文字列 in / 文字列 out にして、
  「マーカーあり / なし / 破損 / 空ファイル」の分岐を I/O なしで網羅テストできるようにする。
- **空エントリ時の挙動**: 有効エントリが 0 件のときは `Require all denied` を出力する。
  これにより「全員期限切れ → 誰も通さない」状態が `.htaccess` 上で明示的な拒否になる
  （コメントのみでは何も制限されないため）。
- **改行コード**: 出力は `\n` 統一。既存ファイルの末尾改行を保持し、追記時は前に空行を 1 つ入れて区切る。
- **期限判定**: `expires_at`（`Y-m-d H:i:s` 文字列）を `$now` と比較。
  `$now` 以前を期限切れとして除外（README のフォーマットに準拠）。

## 5. 成果物

```
src/HtaccessWriter.php           // 本体
tests/HtaccessWriterTest.php     // 単体テスト
```

将来的に CLI / cleanup から呼ぶエントリポイント（`cleanup.php` / `public/index.php`）は
本 Issue の対象外（別 Issue）。本 Issue はライブラリクラス + テストに限定する。

## 6. タスク分解（小さくレビュー可能な単位 / 各ステップでテスト緑を確認）

1. `HtaccessWriter` 雛形（コンストラクタ・マーカー定数）+ テストの土台
2. `filterActive()`: 期限切れ除外 + IP / CIDR 検証 + 重複排除 ＋テスト
3. `render()`: 有効エントリ → マーカー込みブロック生成（プレビュー）＋テスト
4. `replaceBlock()`: マーカーあり / なし / 破損 / 空ファイルの分岐（純粋関数）＋テスト
5. `write()`: 既存読込 + `replaceBlock` + アトミック書込（`flock` + temp + `rename`）＋テスト
6. README / `docs/design.md` に `.htaccess` 生成挙動・マーカー仕様・制約を追記

## 7. 依存関係

- **Issue #1（`AccessEntry` / `AccessRepository`）**: 本来の「有効エントリ取得元」。
  現状 `src/` には `JsonlStore` のみで Issue #1 は未実装。
  → `HtaccessWriter` を**エントリ配列を受け取る形**に設計し、依存を切り離す（§3）。
  Issue #1 完成後は `AccessRepository::active()` 等の戻り値をそのまま渡せばつながる。
- **Issue #2（`JsonlStore`）**: 実装済み。書き込みのアトミック手法（temp + `rename` + `flock`）を踏襲し、実装を一貫させる。

## 8. 品質方針（CLAUDE.md Model Selection Policy）

- ステップ 4・5（マーカー置換 / `.htaccess` への破壊的でない書込 = 最重要のセキュリティロジック）は
  高品質モデルで慎重に実装・レビュー。CLAUDE.md でも「`.htaccess` 関連の判断は高能力モデル」と明記。
- ステップ 1・3・6・テスト雛形は定型作業として低コストモデルに委譲可。

## 9. 既知の制約 / 留意点（実装前に確認すべき点）

- **Apache 2.4 限定**: `Require ip` は 2.4 系の構文。2.2 系（`Order` / `Allow from`）は非対応。
  共有ホスティングが 2.2 の可能性があるため、ドキュメントに前提を明記する。
- **0 件時の全拒否**: 有効 IP が 0 件のときは `Require all denied` を明示出力し、確実に全拒否する。
- **マーカー破損時**: 安全のため書き込みを中断（例外）。利用者が手で壊した場合の復旧手順を README に記載。
- **配置場所への影響**: 生成ブロックを置く `.htaccess` の位置（`<Directory>` / `<Files>` 文脈）次第で
  挙動が変わる。本ツールはブロック生成のみを担い、配置の妥当性は利用者責任とする旨を明記。
- **`flock` / `rename` の前提**: `JsonlStore` と同様、同一ファイルシステム前提・一部の共有ホスティングや
  NFS でロックが完全でない場合がある点を引き継ぐ。
- **テストの安全性**: テストは一時ディレクトリ上の `.htaccess` のみを対象とし、
  実環境の `.htaccess` に触れない。実アクセスデータもコミットしない（Security Rules）。

## 10. アイデア（将来拡張・本 Issue では未実装）

> ステータス: アイデアのみ。本 Issue #3 では Apache 2.4 限定で実装し、以下は次段階の検討材料とする。

### Apache バージョン差し替え（Strategy パターン）

`HtaccessWriter` の処理のうち **バージョン依存なのは「マーカー内側のルール本体の書式」だけ**で、
それ以外（期限切れ除外・IP 検証・重複排除・マーカー置換・アトミック書込）はすべて共通。
このため、ルール本体の生成だけを差し替え可能なインターフェースに切り出せば、
`HtaccessWriter` 本体に手を入れずに 2.2 / 2.4 / 将来の構文に対応できる。

- **インターフェース案** `RuleRenderer`（仮）

  | メソッド | 役割 |
  |---|---|
  | `renderRules(array $ips): string` | 検証済み IP 配列 → マーカー**内側**の文字列を生成 |

- **実装案**

  - `Apache24RuleRenderer`（本 Issue の既定）

    ```apache
    <RequireAny>
        Require ip 1.2.3.4
        Require ip 5.6.7.8
    </RequireAny>
    ```

  - `Apache22RuleRenderer`（将来）

    ```apache
    Order deny,allow
    Deny from all
    Allow from 1.2.3.4
    Allow from 5.6.7.8
    ```

- **組み込み方**: `HtaccessWriter::__construct(..., RuleRenderer $renderer = new Apache24RuleRenderer())`
  のように注入。`render()` / `replaceBlock()` / `write()` は変更不要。
  マーカー（`# BEGIN/END dev-access-manager`）は全バージョン共通のまま使える。

- **利点**
  - 様々な環境の Apache（および将来 nginx 等、別書式）にも `Renderer` 追加だけで対応可能。
  - バージョン依存ロジックが 1 クラスに閉じ、セキュリティ上重要な書込ロジックは共通のまま保てる。

- **留意点 / 後で詰めること**
  - バージョンの**選択方法**: 設定での明示指定が無難（自動判定はサーバ署名に依存し不確実）。
  - 「全拒否」表現がバージョンで異なる（2.4 は `Require all denied`、2.2 は `Deny from all`）。
    0 件時の挙動は Renderer ごとに定義する。
  - 本 Issue ではインターフェースを**先取りで切らず**、まず `Apache24RuleRenderer` 相当を
    `HtaccessWriter` 内に素直に実装し、2 つ目の書式が必要になった時点で抽出する
    （YAGNI / 過度な抽象化を避ける）。
