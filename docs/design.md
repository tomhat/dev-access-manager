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
