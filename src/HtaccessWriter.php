<?php

declare(strict_types=1);

namespace App;

use DateTimeImmutable;
use RuntimeException;

/**
 * Generates an Apache 2.4 allowlist block from active access entries and writes
 * it into a target .htaccess file without disturbing unrelated content.
 *
 * Safety model (see CLAUDE.md Security Rules):
 * - Only the region between the BEGIN/END markers is ever generated or replaced.
 *   Everything outside the markers is preserved verbatim.
 * - If the existing file has broken markers (mismatched, duplicated, or out of
 *   order) the write is refused with an exception rather than risking damage to
 *   unrelated configuration.
 * - Expired entries are excluded; IP addresses are validated; writes are atomic
 *   (temp file + rename) and locked.
 *
 * This class is intentionally decoupled from storage: it consumes an iterable of
 * entries (each an array with "ip" and "expires_at"), so it can be used and
 * tested without AccessRepository. Only Apache 2.4 ("Require ip") output is
 * supported in this iteration; swapping in other syntaxes (e.g. Apache 2.2
 * "Allow from") is noted as a future extension in the plan, not built here.
 */
final class HtaccessWriter
{
    public const BEGIN_MARKER = '# BEGIN dev-access-manager';
    public const END_MARKER = '# END dev-access-manager';

    private DateTimeImmutable $now;

    public function __construct(
        private readonly string $htaccessPath,
        ?DateTimeImmutable $now = null,
    ) {
        $this->now = $now ?? new DateTimeImmutable();
    }

    /**
     * Build the marker-wrapped allowlist block for the given entries without
     * touching the filesystem (preview mode).
     *
     * Invalid or unparseable entries are skipped. If $onInvalid is provided it
     * is called as ($entry, $reason) for each skipped entry, so callers can log
     * or count them instead of having them silently disappear. Expired entries
     * are excluded silently, as that is normal operation rather than an error.
     *
     * @param iterable<array<string,mixed>> $entries
     * @param callable(array<string,mixed>,string):void|null $onInvalid
     */
    public function render(iterable $entries, ?callable $onInvalid = null): string
    {
        return $this->buildBlock($this->filterActive($entries, $onInvalid));
    }

    /**
     * Render the block and merge it into the target .htaccess, replacing an
     * existing marker block or appending a new one. The write is atomic.
     *
     * @param iterable<array<string,mixed>> $entries
     * @param callable(array<string,mixed>,string):void|null $onInvalid
     */
    public function write(iterable $entries, ?callable $onInvalid = null): void
    {
        $block = $this->render($entries, $onInvalid);
        $existing = is_file($this->htaccessPath) ? $this->readExisting() : '';
        $this->atomicWrite($this->replaceBlock($existing, $block));
    }

    /**
     * Keep only active, validly-addressed entries and return their unique IPs in
     * first-seen order.
     *
     * @param iterable<array<string,mixed>> $entries
     * @param callable(array<string,mixed>,string):void|null $onInvalid
     * @return list<string>
     */
    private function filterActive(iterable $entries, ?callable $onInvalid): array
    {
        $seen = [];
        $ips = [];

        foreach ($entries as $entry) {
            $ip = trim((string) ($entry['ip'] ?? ''));
            if (!$this->isValidIp($ip)) {
                $this->reportInvalid($onInvalid, $entry, 'invalid or missing ip');
                continue;
            }

            // An empty expires_at means "no expiration" and stays active. A set
            // but unparseable value is treated as invalid so garbage cannot be
            // mistaken for a permanent allow.
            $expiresAt = trim((string) ($entry['expires_at'] ?? ''));
            if ($expiresAt !== '') {
                $expiry = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $expiresAt);
                if ($expiry === false) {
                    $this->reportInvalid($onInvalid, $entry, 'unparseable expires_at');
                    continue;
                }
                if ($expiry <= $this->now) {
                    continue;
                }
            }

            if (isset($seen[$ip])) {
                continue;
            }
            $seen[$ip] = true;
            $ips[] = $ip;
        }

        return $ips;
    }

    /**
     * @param list<string> $ips
     */
    private function buildBlock(array $ips): string
    {
        $lines = [self::BEGIN_MARKER];

        if ($ips === []) {
            // No active entries: deny everyone explicitly.
            $lines[] = 'Require all denied';
        } else {
            // Any one of the listed IPs is enough to be allowed (OR), so use
            // <RequireAny> rather than <RequireAll> (which would require every
            // IP to match — impossible for a single client).
            $lines[] = '<RequireAny>';
            foreach ($ips as $ip) {
                $lines[] = '    Require ip ' . $ip;
            }
            $lines[] = '</RequireAny>';
        }

        $lines[] = self::END_MARKER;

        return implode("\n", $lines);
    }

    /**
     * Merge $block into $existing. Replaces an existing marker block in place,
     * or appends one if absent. Refuses (throws) on broken markers.
     */
    private function replaceBlock(string $existing, string $block): string
    {
        $beginCount = substr_count($existing, self::BEGIN_MARKER);
        $endCount = substr_count($existing, self::END_MARKER);

        if ($beginCount > 1 || $endCount > 1) {
            throw new RuntimeException(
                'Multiple dev-access-manager markers found in .htaccess; refusing to write.'
            );
        }
        if ($beginCount !== $endCount) {
            throw new RuntimeException(
                'Mismatched dev-access-manager markers in .htaccess; refusing to write.'
            );
        }

        if ($beginCount === 0) {
            if (trim($existing) === '') {
                return $block . "\n";
            }
            // Separate our block from existing content with one blank line.
            return rtrim($existing, "\n") . "\n\n" . $block . "\n";
        }

        $beginPos = strpos($existing, self::BEGIN_MARKER);
        $endPos = strpos($existing, self::END_MARKER);
        if ($beginPos === false || $endPos === false || $endPos < $beginPos) {
            throw new RuntimeException(
                'Malformed dev-access-manager markers in .htaccess; refusing to write.'
            );
        }

        $before = substr($existing, 0, $beginPos);
        $endLineEnd = strpos($existing, "\n", $endPos);
        $after = $endLineEnd === false ? '' : substr($existing, $endLineEnd + 1);

        return $before . $block . ($after === '' ? "\n" : "\n" . $after);
    }

    private function isValidIp(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        if (!str_contains($value, '/')) {
            return filter_var($value, FILTER_VALIDATE_IP) !== false;
        }

        [$addr, $prefix] = explode('/', $value, 2);
        if (filter_var($addr, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if ($prefix === '' || !ctype_digit($prefix)) {
            return false;
        }

        $max = filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? 128 : 32;
        $length = (int) $prefix;

        return $length >= 0 && $length <= $max;
    }

    /**
     * @param callable(array<string,mixed>,string):void|null $onInvalid
     * @param array<string,mixed> $entry
     */
    private function reportInvalid(?callable $onInvalid, array $entry, string $reason): void
    {
        if ($onInvalid !== null) {
            $onInvalid($entry, $reason);
        }
    }

    private function readExisting(): string
    {
        $handle = fopen($this->htaccessPath, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Unable to open file for reading: {$this->htaccessPath}");
        }

        try {
            if (!flock($handle, LOCK_SH)) {
                throw new RuntimeException("Unable to acquire shared lock: {$this->htaccessPath}");
            }

            $contents = stream_get_contents($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }

        return $contents === false ? '' : $contents;
    }

    private function atomicWrite(string $contents): void
    {
        $dir = \dirname($this->htaccessPath);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Unable to create directory: {$dir}");
        }

        $tmp = tempnam($dir, '.htaccess');
        if ($tmp === false) {
            throw new RuntimeException("Unable to create temp file in: {$dir}");
        }

        try {
            if (file_put_contents($tmp, $contents, LOCK_EX) === false) {
                throw new RuntimeException("Unable to write temp file: {$tmp}");
            }

            if (!rename($tmp, $this->htaccessPath)) {
                throw new RuntimeException("Unable to replace file: {$this->htaccessPath}");
            }
        } catch (\Throwable $e) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
            throw $e;
        }
    }
}
