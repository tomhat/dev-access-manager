# dev-access-manager

A lightweight PHP tool to manage temporary IP access for development environments.

## Why?

Have you ever needed temporary access to your development site?

Typical situations include:

- Allowing a client to review a development site for a few days
- Granting temporary access to an external developer or contractor
- Opening access during testing periods
- Working from a café, coworking space, hotel, or mobile hotspot
- Accessing your development environment while traveling
- Automatically revoking expired permissions

Many development environments are protected by IP restrictions or Basic Authentication. However, managing temporary access often becomes a manual and error-prone process.

Developers frequently end up editing `.htaccess` files, adding IP addresses, and later forgetting to remove them.

dev-access-manager was created to solve this problem with a simple, database-free approach.

## Features

- Temporary IP allowlist management
- Expiration date support
- Automatic cleanup of expired entries
- JSON Lines based storage
- Shared hosting friendly
- No database required
- `.htaccess` generation support
- Simple PHP deployment

## Example Use Cases

### Client Review

A client needs temporary access to a development site for one week.

Instead of manually updating `.htaccess` and remembering to remove the IP later, simply:

1. Register the IP address
2. Set an expiration date
3. Generate the allowlist
4. Let automatic cleanup remove expired entries

### Remote Development

You are traveling or working from a temporary location.

Your IP address changes because you are using:

- A hotel network
- A coworking space
- A café Wi-Fi connection
- Mobile tethering

Instead of manually updating server configuration files every time, temporarily authorize your current IP through the management interface.

## Design Goals

- No database dependency
- Shared hosting compatible
- Easy deployment
- Simple file-based storage
- Automatic expiration management

## Non Goals

This project is not intended to provide:

- Enterprise IAM
- LDAP integration
- OAuth authentication
- Firewall management
- Zero Trust networking

## Storage

Access records are stored using JSON Lines format.

Example:

~~~json
{"ip":"1.2.3.4","memo":"Client Review","expires_at":"2026-06-10 23:59:59"}
{"ip":"5.6.7.8","memo":"External Developer","expires_at":"2026-06-15 23:59:59"}
~~~

## .htaccess Generation

Active access entries can be rendered into an Apache **2.4** allowlist and written
into a target `.htaccess` file.

Only the region between these markers is generated or replaced — everything else
in the file is preserved verbatim:

~~~apache
# BEGIN dev-access-manager
<RequireAny>
    Require ip 1.2.3.4
    Require ip 5.6.7.8
</RequireAny>
# END dev-access-manager
~~~

The IPs are combined with `<RequireAny>`, so a client matching **any** one of
them is allowed (OR). With no active entries the block denies everyone:

~~~apache
# BEGIN dev-access-manager
Require all denied
# END dev-access-manager
~~~

Behavior:

- Expired entries (`expires_at` at or before now) are excluded.
- IP addresses are validated; IPv4, IPv6, and CIDR ranges are supported. Invalid
  addresses are skipped (and can be reported via a callback).
- Preview without writing via `render()`; write atomically via `write()`.
- Writes use file locking and a temp-file + `rename()` swap so the target is
  never left half-written.
- If the existing file has broken markers (missing, duplicated, or out of order),
  the write is **refused** rather than risking damage to unrelated configuration.
  Fix or remove the stray markers by hand, then re-run.

Notes / current limitations:

- Apache **2.4** (`Require ip`) only. Apache 2.2 (`Order` / `Allow from`) is not
  yet supported; the generator is structured so other syntaxes can be added later.
- With no active entries the marker block is still written as
  `Require all denied` so that "nobody is allowed" is explicit in the file.

## Local Apache Test Environment (optional)

The PHP built-in server (`php -S`) is convenient for basic UI work but **does not
evaluate `.htaccess`**. Because safe `.htaccess` allowlist generation is a core
feature, an optional Docker-based Apache environment is provided to verify that
generated rules actually take effect.

This environment is **optional**. It is not required for unit tests —
`composer test` runs without Docker.

### Requirements

- Docker and Docker Compose

### Start / stop

~~~sh
docker compose up            # start, then open http://localhost:8080/
docker compose up -d         # start in the background
docker compose down          # stop and remove
docker compose up --build    # rebuild after changing the Apache config
~~~

The container serves `public/` as the document root with `AllowOverride All`, so
a `.htaccess` placed in `public/` is evaluated by Apache. If port `8080` is
already in use, change the host side of the mapping in `docker-compose.yml`.

### Verify that `.htaccess` is evaluated

A `200` response alone does not prove `.htaccess` is read. Toggle the allowlist
and watch the status code change:

~~~sh
cp public/.htaccess.example public/.htaccess   # denies everyone -> 403
curl -s -o /dev/null -w '%{http_code}\n' http://localhost:8080/   # expect 403
~~~

Replace the block body with `Require all granted` and the same request returns
`200`. A `403`/`200` toggle confirms Apache is evaluating `.htaccess` (with
`AllowOverride None` you would get `200` either way).

The smoke test script automates this check:

~~~sh
docker compose up -d
scripts/apache-smoke-test.sh
~~~

The real `public/.htaccess` is **git-ignored** so generated or real allowlist
data is never committed; only `public/.htaccess.example` is tracked.

### Notes

- **`AllowOverride All` is intentional for testing.** Production / shared hosting
  may disallow or ignore `.htaccess` regardless. This environment is not a
  production template.
- **Source IP behind Docker is the bridge gateway**, not `127.0.0.1`. To test
  `Require ip` matching, check the `REMOTE_ADDR` shown by `public/index.php` and
  use that address. See
  [docs/plans/issue-4-local-apache-test-environment.md](docs/plans/issue-4-local-apache-test-environment.md).

## Status

This project is currently under active development.

Contributions, feedback, issues, and pull requests are welcome.
