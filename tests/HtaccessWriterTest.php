<?php

declare(strict_types=1);

namespace App\Tests;

use App\HtaccessWriter;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class HtaccessWriterTest extends TestCase
{
    private string $path;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/htaccess_writer_test_' . bin2hex(random_bytes(8)) . '.htaccess';
        $this->now = new DateTimeImmutable('2026-06-04 12:00:00');
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    private function writer(): HtaccessWriter
    {
        return new HtaccessWriter($this->path, $this->now);
    }

    // --- render() / filtering ---------------------------------------------

    public function testRenderProducesApache24Block(): void
    {
        $out = $this->writer()->render([
            ['ip' => '1.2.3.4', 'expires_at' => '2026-06-10 23:59:59'],
            ['ip' => '5.6.7.8', 'expires_at' => '2026-06-15 23:59:59'],
        ]);

        $expected = implode("\n", [
            HtaccessWriter::BEGIN_MARKER,
            '<RequireAll>',
            '    Require ip 1.2.3.4',
            '    Require ip 5.6.7.8',
            '</RequireAll>',
            HtaccessWriter::END_MARKER,
        ]);

        self::assertSame($expected, $out);
    }

    public function testRenderExcludesExpiredEntries(): void
    {
        $out = $this->writer()->render([
            ['ip' => '1.1.1.1', 'expires_at' => '2026-06-01 00:00:00'], // expired
            ['ip' => '2.2.2.2', 'expires_at' => '2026-06-10 00:00:00'], // active
        ]);

        self::assertStringNotContainsString('Require ip 1.1.1.1', $out);
        self::assertStringContainsString('Require ip 2.2.2.2', $out);
    }

    public function testEntryExpiringExactlyNowIsExcluded(): void
    {
        $out = $this->writer()->render([
            ['ip' => '1.1.1.1', 'expires_at' => '2026-06-04 12:00:00'], // == now
        ]);

        self::assertStringNotContainsString('Require ip', $out);
    }

    public function testEntryWithoutExpiryIsTreatedAsActive(): void
    {
        $out = $this->writer()->render([
            ['ip' => '9.9.9.9'],
            ['ip' => '8.8.8.8', 'expires_at' => ''],
        ]);

        self::assertStringContainsString('Require ip 9.9.9.9', $out);
        self::assertStringContainsString('Require ip 8.8.8.8', $out);
    }

    public function testRenderDeduplicatesIps(): void
    {
        $out = $this->writer()->render([
            ['ip' => '1.2.3.4', 'expires_at' => '2026-06-10 00:00:00'],
            ['ip' => '1.2.3.4', 'expires_at' => '2026-06-20 00:00:00'],
        ]);

        self::assertSame(1, substr_count($out, 'Require ip 1.2.3.4'));
    }

    public function testRenderAcceptsIpv6AndCidr(): void
    {
        $out = $this->writer()->render([
            ['ip' => '203.0.113.0/24'],
            ['ip' => '2001:db8::/32'],
            ['ip' => '2001:db8::1'],
        ]);

        self::assertStringContainsString('Require ip 203.0.113.0/24', $out);
        self::assertStringContainsString('Require ip 2001:db8::/32', $out);
        self::assertStringContainsString('Require ip 2001:db8::1', $out);
    }

    public function testRenderSkipsInvalidIpsAndReportsThem(): void
    {
        $invalid = [];
        $out = $this->writer()->render(
            [
                ['ip' => 'not-an-ip'],
                ['ip' => '1.2.3.4/99'],   // bad prefix
                ['ip' => ''],             // missing
                ['ip' => '10.0.0.1'],     // valid
            ],
            function (array $entry, string $reason) use (&$invalid): void {
                $invalid[] = [$entry['ip'] ?? null, $reason];
            }
        );

        self::assertStringContainsString('Require ip 10.0.0.1', $out);
        self::assertCount(3, $invalid);
        self::assertSame('invalid or missing ip', $invalid[0][1]);
    }

    public function testRenderReportsUnparseableExpiry(): void
    {
        $invalid = [];
        $out = $this->writer()->render(
            [['ip' => '1.2.3.4', 'expires_at' => 'soon']],
            function (array $entry, string $reason) use (&$invalid): void {
                $invalid[] = $reason;
            }
        );

        self::assertStringNotContainsString('Require ip', $out);
        self::assertSame(['unparseable expires_at'], $invalid);
    }

    public function testRenderWithNoActiveEntriesEmitsEmptyBlock(): void
    {
        $out = $this->writer()->render([]);

        $expected = implode("\n", [
            HtaccessWriter::BEGIN_MARKER,
            '# No active entries.',
            HtaccessWriter::END_MARKER,
        ]);

        self::assertSame($expected, $out);
        self::assertStringNotContainsString('Require ip', $out);
    }

    // --- write(): marker handling -----------------------------------------

    public function testWriteCreatesFileWhenMissing(): void
    {
        $this->writer()->write([['ip' => '1.2.3.4']]);

        $contents = file_get_contents($this->path);
        self::assertStringContainsString(HtaccessWriter::BEGIN_MARKER, $contents);
        self::assertStringContainsString('Require ip 1.2.3.4', $contents);
        self::assertStringContainsString(HtaccessWriter::END_MARKER, $contents);
    }

    public function testWriteAppendsBlockAndPreservesExistingContent(): void
    {
        file_put_contents($this->path, "Options -Indexes\nDirectoryIndex index.php\n");

        $this->writer()->write([['ip' => '1.2.3.4']]);

        $contents = file_get_contents($this->path);
        self::assertStringContainsString('Options -Indexes', $contents);
        self::assertStringContainsString('DirectoryIndex index.php', $contents);
        self::assertStringContainsString('Require ip 1.2.3.4', $contents);
        // Existing content stays before our block.
        self::assertLessThan(
            strpos($contents, HtaccessWriter::BEGIN_MARKER),
            strpos($contents, 'Options -Indexes')
        );
    }

    public function testWriteReplacesExistingBlockInPlacePreservingSurroundings(): void
    {
        $existing = implode("\n", [
            '# top',
            HtaccessWriter::BEGIN_MARKER,
            '<RequireAll>',
            '    Require ip 9.9.9.9',
            '</RequireAll>',
            HtaccessWriter::END_MARKER,
            '# bottom',
            '',
        ]);
        file_put_contents($this->path, $existing);

        $this->writer()->write([['ip' => '1.2.3.4']]);

        $contents = file_get_contents($this->path);
        self::assertStringContainsString('# top', $contents);
        self::assertStringContainsString('# bottom', $contents);
        self::assertStringContainsString('Require ip 1.2.3.4', $contents);
        self::assertStringNotContainsString('Require ip 9.9.9.9', $contents);
        // Exactly one marker pair remains.
        self::assertSame(1, substr_count($contents, HtaccessWriter::BEGIN_MARKER));
        self::assertSame(1, substr_count($contents, HtaccessWriter::END_MARKER));
    }

    public function testWriteIsIdempotentAcrossRepeatedRuns(): void
    {
        $writer = $this->writer();
        $writer->write([['ip' => '1.2.3.4']]);
        $first = file_get_contents($this->path);

        $writer->write([['ip' => '1.2.3.4']]);
        $second = file_get_contents($this->path);

        self::assertSame($first, $second);
    }

    public function testWriteRefusesWhenEndMarkerMissing(): void
    {
        file_put_contents($this->path, "# top\n" . HtaccessWriter::BEGIN_MARKER . "\nRequire ip 9.9.9.9\n");

        $this->expectException(RuntimeException::class);
        $this->writer()->write([['ip' => '1.2.3.4']]);
    }

    public function testWriteRefusesWhenMarkersDuplicated(): void
    {
        $broken = implode("\n", [
            HtaccessWriter::BEGIN_MARKER,
            HtaccessWriter::END_MARKER,
            HtaccessWriter::BEGIN_MARKER,
            HtaccessWriter::END_MARKER,
        ]);
        file_put_contents($this->path, $broken);

        $this->expectException(RuntimeException::class);
        $this->writer()->write([['ip' => '1.2.3.4']]);
    }

    public function testWriteRefusesWhenMarkersOutOfOrder(): void
    {
        $broken = HtaccessWriter::END_MARKER . "\n" . HtaccessWriter::BEGIN_MARKER . "\n";
        file_put_contents($this->path, $broken);

        $this->expectException(RuntimeException::class);
        $this->writer()->write([['ip' => '1.2.3.4']]);
    }

    public function testWriteDoesNotModifyFileWhenRefusing(): void
    {
        $broken = "# top\n" . HtaccessWriter::BEGIN_MARKER . "\n";
        file_put_contents($this->path, $broken);

        try {
            $this->writer()->write([['ip' => '1.2.3.4']]);
            self::fail('Expected RuntimeException');
        } catch (RuntimeException) {
            // expected
        }

        self::assertSame($broken, file_get_contents($this->path));
    }
}
