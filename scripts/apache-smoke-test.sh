#!/usr/bin/env bash
#
# dev-access-manager: optional Apache smoke test (Issue #4).
#
# Proves that the local Apache environment actually EVALUATES public/.htaccess,
# by toggling the allowlist between "deny all" (expect 403) and "allow all"
# (expect 200). With AllowOverride None both would be 200, so a passing run
# confirms .htaccess is in effect.
#
# This is NOT part of the unit test suite and is not required for `composer
# test`. It needs the Docker environment running:
#
#   docker compose up -d
#   scripts/apache-smoke-test.sh
#
set -euo pipefail

URL="${URL:-http://localhost:8080/}"
HTACCESS="$(cd "$(dirname "$0")/.." && pwd)/public/.htaccess"

# Restore the original .htaccess state (or remove it) on exit so the smoke test
# leaves no generated/real allowlist behind.
had_htaccess=0
backup=""
if [ -f "$HTACCESS" ]; then
    had_htaccess=1
    backup="$(mktemp)"
    cp "$HTACCESS" "$backup"
fi

cleanup() {
    if [ "$had_htaccess" -eq 1 ]; then
        cp "$backup" "$HTACCESS"
        rm -f "$backup"
    else
        rm -f "$HTACCESS"
    fi
}
trap cleanup EXIT

http_code() {
    curl -s -o /dev/null -w '%{http_code}' "$URL"
}

fail() {
    echo "FAIL: $1" >&2
    exit 1
}

echo "Smoke testing $URL"

# 1) Deny all -> expect 403 (proves .htaccess is evaluated).
cat > "$HTACCESS" <<'EOF'
# BEGIN dev-access-manager
Require all denied
# END dev-access-manager
EOF
code="$(http_code)"
[ "$code" = "403" ] || fail "deny-all expected 403 but got $code (is AllowOverride All effective?)"
echo "  deny all  -> $code (ok)"

# 2) Allow all -> expect 200.
cat > "$HTACCESS" <<'EOF'
# BEGIN dev-access-manager
Require all granted
# END dev-access-manager
EOF
code="$(http_code)"
[ "$code" = "200" ] || fail "allow-all expected 200 but got $code"
echo "  allow all -> $code (ok)"

echo "PASS: Apache evaluates public/.htaccess"
