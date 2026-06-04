# Issue #2 実装計画: JSON Lines Storage

> 関連: [Issue #2 JSON Lines Storage](../../README.md), `docs/design.md`, `CLAUDE.md`
> ステータス: 計画（未着手 / コード未変更）

## 1. 位置づけ

CLAUDE.md のアーキテクチャでいう `JsonlStore` コンポーネントを実装する。

本 Issue では **汎用の JSON Lines 保存プリミティブ** のみを作る。
アクセス管理のドメイン知識（IP 検証、有効期限判定など）は持たせず、
それらは後続の `AccessEntry` / `AccessRepository`（Issue #1）に委ねる。

> CLAUDE.md 方針: 「JSON Lines storage はあくまで実装詳細。プロジェクトの価値は
> 一時的な開発アクセス管理であり、汎用 JSON Lines データベースではない。」

## 2. スコープ（Issue #2 チェックリストとの対応）

| Issue 要件 | 実装方針 |
|---|---|
| Append records | `append()` で 1 レコード = 1 行を `LOCK_EX` 付きで追記 |
| Read all records | `all()` で全行を読み配列で返す |
| Ignore empty lines | 空行・空白のみの行はスキップ |
| Handle invalid JSON safely | `json_decode` 失敗行は例外を投げず黙ってスキップ（破損行で全体を壊さない） |
| File locking | 書き込み時 `flock(LOCK_EX)`、読み込み時 `flock(LOCK_SH)` |
| Record IDs | `append` 時に `id` 未指定ならランダム hex を自動採番 |
| created_at / updated_at | `append` 時に両方セット。更新時 `update()` で `updated_at` を更新 |

## 3. 確定した方針

- **テスト**: PHPUnit（`composer.json` の `require-dev`）。
  `vendor/` は `.gitignore` 済みで、共有ホスティングへの本番デプロイには影響しない。
- **ID 採番**: `bin2hex(random_bytes(16))` によるランダム hex。
  ファイルロック競合に強く、追記時に既存全件を読む必要がない。
  （連番方式は採番時に全件読込とロックが必要で、共有ホスティングの同時アクセスに弱いため不採用。）

## 4. クラス設計 (`src/JsonlStore.php`)

| メソッド | 役割 |
|---|---|
| `__construct(string $path)` | 対象 `.jsonl` パスを保持 |
| `all(): array` | 全件読込。`LOCK_SH`、空行スキップ、不正 JSON 行はスキップ |
| `append(array $record): array` | `id` / `created_at` / `updated_at` を補完し `LOCK_EX` で 1 行追記、補完後レコードを返す |
| `replaceAll(array $records): void` | temp ファイル書込 + `rename()` によるアトミック全置換 |
| `update(string $id, array $changes): ?array` | 対象 ID の値を変更し `updated_at` を更新して `replaceAll` |
| `delete(string $id): bool` | 対象 ID を除外して `replaceAll` |

`update` / `delete` は Issue #2 の ID・`updated_at` 要件を実際に活かすために含めるが、
ドメイン判定（有効期限など）は持たせず、純粋なストレージ操作に限定する。

### 設計上のポイント

- **アトミック書き込み**: `replaceAll` は同一ディレクトリに temp ファイルを書き `rename()` する
  （同一ファイルシステム内ならアトミック）。CLAUDE.md「Prefer atomic writes」に対応。
- **append のロック**: `fopen(..., 'ab')` + `flock(LOCK_EX)` で追記。
  同時アクセス時に行が混ざらないようにする。
- **不正行の扱い**: スキップのみ（破棄・上書きはしない）。
  `all()` は安全側に倒し、破損で全データが読めなくなる事態を防ぐ。
- **ファイル未存在**: `all()` は空配列を返す。`append` は必要に応じてファイルを作成。
- **エンコード**: `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES` で人間可読に
  （CLAUDE.md「Human-readable data files」）。各行末は `\n`。

## 5. 成果物（初回のためディレクトリ新設）

```
composer.json          // PSR-4 (App\ -> src/) + require-dev: phpunit、autoload-dev
src/JsonlStore.php      // 本体
tests/JsonlStoreTest.php
phpunit.xml            // テスト設定（最小）
.gitignore             // vendor/, /data/, data/*.jsonl を除外
```

`.gitignore` で実データを除外するのは Security Rules「Never commit real access data」に対応。

## 6. タスク分解（小さくレビュー可能な単位 / 各ステップでテスト緑を確認）

1. `composer.json` / ディレクトリ雛形 / `.gitignore` / `phpunit.xml`
2. `JsonlStore::all()`（読み込み・空行 / 不正行処理）＋テスト
3. `JsonlStore::append()`（ID 採番・タイムスタンプ・`LOCK_EX`）＋テスト
4. `JsonlStore::replaceAll()`（アトミック書込）＋ `update()` / `delete()` ＋テスト
5. README / `docs/design.md` に保存フォーマットとファイルロック挙動を追記

## 7. 品質方針（CLAUDE.md Model Selection Policy）

- ステップ 3・4（ファイルロック / アトミック書込 = アクセス制御の土台）は高品質で実装。
- ステップ 1・2・5・テスト雛形は定型作業として低コストに。

## 8. 既知の制約 / 留意点

- `rename()` のアトミック性は同一ファイルシステム内が前提。temp ファイルは対象と同一ディレクトリに作る。
- `flock()` は一部の共有ホスティング / ネットワークファイルシステム（NFS 等）で
  完全には機能しない場合がある。ドキュメントに明記する。
- 本 Issue は同期的・単一プロセス前提のシンプルな実装。大量レコードや高頻度書込は対象外。
