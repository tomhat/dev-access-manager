<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

/**
 * A simple, database-free JSON Lines storage primitive.
 *
 * One record is stored per line as a JSON object. The store is intentionally
 * generic: it knows nothing about access entries, IP addresses, or expiration.
 * Domain logic belongs in higher-level classes (e.g. AccessRepository).
 *
 * Design notes:
 * - Writes use an exclusive lock (LOCK_EX); reads use a shared lock (LOCK_SH).
 * - Full rewrites are atomic: a temp file in the same directory is written and
 *   then rename()d over the target.
 * - Invalid JSON lines are skipped, never thrown, so one corrupt line cannot
 *   make the whole file unreadable. A callback hook allows future logging or
 *   counting of invalid lines without changing the default behavior.
 */
final class JsonlStore
{
    public function __construct(private readonly string $path)
    {
    }

    /**
     * Read all records from the file.
     *
     * Empty lines are ignored. Lines that are not valid JSON objects are
     * skipped. If $onInvalidLine is provided it is called for each skipped
     * line as ($lineNumber, $rawLine), which leaves room for logging or
     * tracking an invalid count.
     *
     * @param callable(int,string):void|null $onInvalidLine
     * @return array<int,array<string,mixed>>
     */
    public function all(?callable $onInvalidLine = null): array
    {
        if (!is_file($this->path)) {
            return [];
        }

        $handle = fopen($this->path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Unable to open file for reading: {$this->path}");
        }

        $records = [];
        try {
            if (!flock($handle, LOCK_SH)) {
                throw new RuntimeException("Unable to acquire shared lock: {$this->path}");
            }

            $lineNumber = 0;
            while (($line = fgets($handle)) !== false) {
                $lineNumber++;
                $trimmed = trim($line);
                if ($trimmed === '') {
                    continue;
                }

                // A record is a JSON object. Objects always start with "{";
                // arrays and scalars are treated as invalid lines.
                $decoded = $trimmed[0] === '{' ? json_decode($trimmed, true) : null;
                if (!is_array($decoded)) {
                    if ($onInvalidLine !== null) {
                        $onInvalidLine($lineNumber, $trimmed);
                    }
                    continue;
                }

                $records[] = $decoded;
            }

            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }

        return $records;
    }

    /**
     * Append a single record as one JSON line.
     *
     * The stored record is enriched with an "id" (random hex, unless already
     * provided) and "created_at" / "updated_at" timestamps. The enriched
     * record is returned.
     *
     * @param array<string,mixed> $record
     * @return array<string,mixed>
     */
    public function append(array $record): array
    {
        $now = $this->now();

        if (!isset($record['id']) || $record['id'] === '') {
            $record['id'] = $this->generateId();
        }
        $record['created_at'] ??= $now;
        $record['updated_at'] = $now;

        $handle = fopen($this->path, 'ab');
        if ($handle === false) {
            throw new RuntimeException("Unable to open file for appending: {$this->path}");
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException("Unable to acquire exclusive lock: {$this->path}");
            }

            if (fwrite($handle, $this->encode($record) . "\n") === false) {
                throw new RuntimeException("Unable to write record: {$this->path}");
            }

            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }

        return $record;
    }

    /**
     * Replace the entire file contents atomically with the given records.
     *
     * A temp file in the same directory is written and then rename()d over the
     * target, so readers never observe a partially written file.
     *
     * @param array<int,array<string,mixed>> $records
     */
    public function replaceAll(array $records): void
    {
        $dir = \dirname($this->path);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Unable to create directory: {$dir}");
        }

        $tmp = tempnam($dir, '.jsonl');
        if ($tmp === false) {
            throw new RuntimeException("Unable to create temp file in: {$dir}");
        }

        try {
            $buffer = '';
            foreach ($records as $record) {
                $buffer .= $this->encode($record) . "\n";
            }

            if (file_put_contents($tmp, $buffer, LOCK_EX) === false) {
                throw new RuntimeException("Unable to write temp file: {$tmp}");
            }

            if (!rename($tmp, $this->path)) {
                throw new RuntimeException("Unable to replace file: {$this->path}");
            }
        } catch (\Throwable $e) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
            throw $e;
        }
    }

    /**
     * Update the record matching $id by merging $changes and refreshing
     * "updated_at". Returns the updated record, or null if no match was found.
     *
     * @param array<string,mixed> $changes
     * @return array<string,mixed>|null
     */
    public function update(string $id, array $changes): ?array
    {
        $records = $this->all();
        $updated = null;

        foreach ($records as $index => $record) {
            if (($record['id'] ?? null) === $id) {
                unset($changes['id'], $changes['created_at']);
                $record = array_merge($record, $changes);
                $record['updated_at'] = $this->now();
                $records[$index] = $record;
                $updated = $record;
                break;
            }
        }

        if ($updated === null) {
            return null;
        }

        $this->replaceAll($records);

        return $updated;
    }

    /**
     * Delete the record matching $id. Returns true if a record was removed.
     */
    public function delete(string $id): bool
    {
        $records = $this->all();
        $kept = [];
        $removed = false;

        foreach ($records as $record) {
            if (($record['id'] ?? null) === $id) {
                $removed = true;
                continue;
            }
            $kept[] = $record;
        }

        if (!$removed) {
            return false;
        }

        $this->replaceAll(array_values($kept));

        return true;
    }

    /**
     * @param array<string,mixed> $record
     */
    private function encode(array $record): string
    {
        $json = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $json;
    }

    private function generateId(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function now(): string
    {
        return date('Y-m-d H:i:s');
    }
}
