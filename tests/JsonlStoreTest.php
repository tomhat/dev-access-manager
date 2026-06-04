<?php

declare(strict_types=1);

namespace App\Tests;

use App\JsonlStore;
use PHPUnit\Framework\TestCase;

final class JsonlStoreTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/jsonl_store_test_' . bin2hex(random_bytes(8)) . '.jsonl';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    public function testAllReturnsEmptyArrayWhenFileMissing(): void
    {
        $store = new JsonlStore($this->path);

        self::assertSame([], $store->all());
    }

    public function testAppendEnrichesRecordWithIdAndTimestamps(): void
    {
        $store = new JsonlStore($this->path);

        $saved = $store->append(['ip' => '1.2.3.4', 'memo' => 'Client']);

        self::assertArrayHasKey('id', $saved);
        self::assertNotSame('', $saved['id']);
        self::assertArrayHasKey('created_at', $saved);
        self::assertArrayHasKey('updated_at', $saved);
        self::assertSame('1.2.3.4', $saved['ip']);
    }

    public function testAppendGeneratesUniqueIds(): void
    {
        $store = new JsonlStore($this->path);

        $a = $store->append(['ip' => '1.1.1.1']);
        $b = $store->append(['ip' => '2.2.2.2']);

        self::assertNotSame($a['id'], $b['id']);
    }

    public function testAppendRespectsProvidedId(): void
    {
        $store = new JsonlStore($this->path);

        $saved = $store->append(['id' => 'custom-id', 'ip' => '1.1.1.1']);

        self::assertSame('custom-id', $saved['id']);
    }

    public function testAllReadsAppendedRecordsInOrder(): void
    {
        $store = new JsonlStore($this->path);
        $store->append(['ip' => '1.1.1.1']);
        $store->append(['ip' => '2.2.2.2']);

        $records = $store->all();

        self::assertCount(2, $records);
        self::assertSame('1.1.1.1', $records[0]['ip']);
        self::assertSame('2.2.2.2', $records[1]['ip']);
    }

    public function testAllIgnoresEmptyLines(): void
    {
        file_put_contents(
            $this->path,
            '{"ip":"1.1.1.1"}' . "\n\n   \n" . '{"ip":"2.2.2.2"}' . "\n"
        );
        $store = new JsonlStore($this->path);

        $records = $store->all();

        self::assertCount(2, $records);
    }

    public function testAllSkipsInvalidJsonLines(): void
    {
        file_put_contents(
            $this->path,
            '{"ip":"1.1.1.1"}' . "\n" . 'not json' . "\n" . '{"ip":"2.2.2.2"}' . "\n"
        );
        $store = new JsonlStore($this->path);

        $records = $store->all();

        self::assertCount(2, $records);
        self::assertSame('1.1.1.1', $records[0]['ip']);
        self::assertSame('2.2.2.2', $records[1]['ip']);
    }

    public function testAllInvokesCallbackForInvalidLines(): void
    {
        file_put_contents(
            $this->path,
            '{"ip":"1.1.1.1"}' . "\n" . 'broken' . "\n" . '[1,2,3]' . "\n" . '{"ip":"2.2.2.2"}' . "\n"
        );
        $store = new JsonlStore($this->path);

        $invalid = [];
        $records = $store->all(function (int $lineNumber, string $raw) use (&$invalid): void {
            $invalid[] = [$lineNumber, $raw];
        });

        self::assertCount(2, $records);
        self::assertCount(2, $invalid);
        self::assertSame(2, $invalid[0][0]);
        self::assertSame('broken', $invalid[0][1]);
        self::assertSame(3, $invalid[1][0]);
    }

    public function testReplaceAllOverwritesContents(): void
    {
        $store = new JsonlStore($this->path);
        $store->append(['ip' => '1.1.1.1']);

        $store->replaceAll([
            ['id' => 'a', 'ip' => '9.9.9.9'],
            ['id' => 'b', 'ip' => '8.8.8.8'],
        ]);

        $records = $store->all();
        self::assertCount(2, $records);
        self::assertSame('9.9.9.9', $records[0]['ip']);
        self::assertSame('8.8.8.8', $records[1]['ip']);
    }

    public function testReplaceAllCreatesFileWhenMissing(): void
    {
        $store = new JsonlStore($this->path);

        $store->replaceAll([['id' => 'a', 'ip' => '1.1.1.1']]);

        self::assertCount(1, $store->all());
    }

    public function testUpdateModifiesMatchingRecordAndRefreshesUpdatedAt(): void
    {
        $store = new JsonlStore($this->path);
        $saved = $store->append(['ip' => '1.1.1.1', 'memo' => 'old']);

        $updated = $store->update($saved['id'], ['memo' => 'new']);

        self::assertNotNull($updated);
        self::assertSame('new', $updated['memo']);
        self::assertSame($saved['created_at'], $updated['created_at']);

        $records = $store->all();
        self::assertCount(1, $records);
        self::assertSame('new', $records[0]['memo']);
    }

    public function testUpdateCannotChangeIdOrCreatedAt(): void
    {
        $store = new JsonlStore($this->path);
        $saved = $store->append(['ip' => '1.1.1.1']);

        $updated = $store->update($saved['id'], [
            'id' => 'hacked',
            'created_at' => '2000-01-01 00:00:00',
            'memo' => 'x',
        ]);

        self::assertNotNull($updated);
        self::assertSame($saved['id'], $updated['id']);
        self::assertSame($saved['created_at'], $updated['created_at']);
    }

    public function testUpdateReturnsNullWhenNotFound(): void
    {
        $store = new JsonlStore($this->path);
        $store->append(['ip' => '1.1.1.1']);

        self::assertNull($store->update('missing', ['memo' => 'x']));
    }

    public function testDeleteRemovesMatchingRecord(): void
    {
        $store = new JsonlStore($this->path);
        $a = $store->append(['ip' => '1.1.1.1']);
        $store->append(['ip' => '2.2.2.2']);

        self::assertTrue($store->delete($a['id']));

        $records = $store->all();
        self::assertCount(1, $records);
        self::assertSame('2.2.2.2', $records[0]['ip']);
    }

    public function testDeleteReturnsFalseWhenNotFound(): void
    {
        $store = new JsonlStore($this->path);
        $store->append(['ip' => '1.1.1.1']);

        self::assertFalse($store->delete('missing'));
        self::assertCount(1, $store->all());
    }

    public function testRoundTripPreservesUnicode(): void
    {
        $store = new JsonlStore($this->path);
        $store->append(['memo' => '日本語メモ', 'url' => 'https://example.com/path']);

        $records = $store->all();
        self::assertSame('日本語メモ', $records[0]['memo']);
        self::assertSame('https://example.com/path', $records[0]['url']);

        // Human-readable storage: no escaped slashes or unicode escapes on disk.
        $raw = file_get_contents($this->path);
        self::assertStringContainsString('日本語メモ', $raw);
        self::assertStringNotContainsString('\\/', $raw);
    }
}
