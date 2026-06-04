<?php

declare(strict_types=1);

/**
 * Placeholder document-root entry point for the local Apache test environment
 * (Issue #4). It exists so the Apache container has something to serve and so
 * the source IP Apache sees (REMOTE_ADDR) can be inspected when verifying
 * `.htaccess` allowlists.
 *
 * This is a temporary stand-in. The real management UI (`public/index.php`,
 * Issue #1) is expected to replace it.
 */

header('Content-Type: text/plain; charset=utf-8');

echo "dev-access-manager: apache OK\n";
echo 'REMOTE_ADDR: ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown') . "\n";
