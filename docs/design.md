# Design

## Goal

Temporary access management for development environments.

## Requirements

- No database
- Shared hosting compatible
- Expiration support
- Automatic cleanup
- .htaccess generation
- JSON Lines storage

## Non Goals

- Enterprise IAM
- LDAP
- OAuth
- Firewall control

## .htaccess Generation (HtaccessWriter)

- Generates an Apache 2.4 `Require ip` allowlist from active entries, combined
  with `<RequireAny>` (a client matching any listed IP is allowed). With no
  active entries it emits `Require all denied`.
- Marker-based updates: only the `# BEGIN/END dev-access-manager` block is
  touched; unrelated content is preserved.
- Decoupled from storage: consumes an iterable of entries (`ip` / `expires_at`),
  so it works without AccessRepository and is unit-testable in isolation.
- Excludes expired entries, validates IPs (IPv4/IPv6/CIDR), and writes atomically
  with file locking (temp file + `rename()`).
- Refuses to write when existing markers are broken (mismatched / duplicated /
  out of order), to avoid destructive edits.
- Apache 2.4 only for now. Version-specific syntax (e.g. 2.2 `Allow from`) is a
  planned extension via a swappable rule renderer — see
  `docs/plans/issue-3-htaccess-generator.md`.

## Test Environments

- Unit tests (PHPUnit) cover the generated output itself and run without any
  server (`composer test`). They are the required, always-green suite.
- The PHP built-in server does not evaluate `.htaccess`, so Apache behavior is
  verified separately in an **optional** Docker-based Apache environment
  (`docker compose up`, serving `public/` with `AllowOverride All`). It confirms
  that generated allowlists actually take effect, and is deliberately not a
  dependency of the unit tests — see
  `docs/plans/issue-4-local-apache-test-environment.md`.
