<?php

declare(strict_types=1);

namespace ExeLearningNextcloud\ContentDelivery\Tests;

use ExeLearningNextcloud\ContentDelivery\AssetResponse;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/lib/ContentDelivery/AssetResponse.php';

final class AssetResponseTest extends TestCase
{
    private string $asset;

    protected function setUp(): void
    {
        $this->asset = (string) tempnam(sys_get_temp_dir(), 'asset');
    }

    protected function tearDown(): void
    {
        unlink($this->asset);
    }

    public function testHostAdaptersCanParseHeadersWithoutPlanningAResponse(): void
    {
        self::assertSame(['start' => 2, 'end' => 4], AssetResponse::range('bytes=2-4', 10));
        self::assertTrue(AssetResponse::matches('W/"key"', 'key'));
        self::assertFalse(AssetResponse::matches('"a,*,b"', 'key'));
    }

    /** @return iterable<string, array{?string, int, int, int, ?string}> */
    public static function ranges(): iterable
    {
        yield 'no range' => [null, 200, 0, 10, null];
        yield 'closed' => ['bytes=2-5', 206, 2, 4, 'bytes 2-5/10'];
        yield 'single byte' => ['bytes=0-0', 206, 0, 1, 'bytes 0-0/10'];
        yield 'last byte' => ['bytes=9-9', 206, 9, 1, 'bytes 9-9/10'];
        yield 'open' => ['bytes=7-', 206, 7, 3, 'bytes 7-9/10'];
        yield 'suffix' => ['bytes=-4', 206, 6, 4, 'bytes 6-9/10'];
        yield 'whole suffix' => ['bytes=-10', 206, 0, 10, 'bytes 0-9/10'];
        yield 'long suffix' => ['bytes=-999', 206, 0, 10, 'bytes 0-9/10'];
        yield 'end past size' => ['bytes=2-10', 206, 2, 8, 'bytes 2-9/10'];
        yield 'huge end' => ['bytes=2-9999999999999999999999999', 206, 2, 8, 'bytes 2-9/10'];
        yield 'case and spaces' => [' BYTES=1-2 ', 206, 1, 2, 'bytes 1-2/10'];
        yield 'huge start' => ['bytes=9999999999999999999999999-', 416, 0, 0, 'bytes */10'];
        yield 'start at size' => ['bytes=10-', 416, 0, 0, 'bytes */10'];
        yield 'empty suffix' => ['bytes=-0', 416, 0, 0, 'bytes */10'];
        yield 'reversed' => ['bytes=3-2', 200, 0, 10, null];
        yield 'reversed past size' => ['bytes=12-2', 200, 0, 10, null];
        yield 'no bounds' => ['bytes=-', 200, 0, 10, null];
        yield 'multipart' => ['bytes=0-1,4-7', 200, 0, 10, null];
        yield 'other unit' => ['items=1-2', 200, 0, 10, null];
        yield 'prefix' => ['xbytes=1-2', 200, 0, 10, null];
        yield 'suffix text' => ['bytes=1-2x', 200, 0, 10, null];
    }

    /** @dataProvider ranges */
    #[DataProvider('ranges')]
    public function testRanges(?string $range, int $status, int $offset, int $length, ?string $contentRange): void
    {
        $headers = ['ETag' => '"abc"', 'Accept-Ranges' => 'bytes'];
        if ($contentRange !== null) {
            $headers['Content-Range'] = $contentRange;
        }
        if ($status !== 416) {
            $headers['Content-Length'] = (string) $length;
        }
        self::assertSame(
            ['status' => $status, 'headers' => $headers, 'offset' => $offset, 'length' => $length],
            AssetResponse::plan(10, 'abc', $range)
        );
    }

    /** @return iterable<string, array{string, bool}> */
    public static function ifNoneMatch(): iterable
    {
        yield 'strong' => ['"abc"', true];
        yield 'weak' => ['W/"abc"', true];
        yield 'list' => ['"other", "abc"', true];
        yield 'tight list' => ['"other","abc"', true];
        yield 'empty list items' => [', "other" ,, W/"abc" ,', true];
        yield 'tabs' => ["\t\"abc\"\t", true];
        yield 'any' => ['*', true];
        yield 'any with spaces' => [' * ', true];
        yield 'other' => ['"other"', false];
        yield 'prefix' => ['"abcd"', false];
        yield 'empty tag' => ['""', false];
        yield 'comma inside a tag' => ['"a,*,b"', false];
        yield 'comma inside a tag with ours' => ['"x,abc"', false];
        yield 'any inside a list' => ['"other", *', false];
        yield 'unquoted' => ['abc', false];
        yield 'lower case weak' => ['w/"abc"', false];
        yield 'unterminated' => ['"abc', false];
        yield 'text around' => ['x"abc"', false];
        yield 'text after' => ['"abc"x', false];
        yield 'space inside' => ['"a bc"', false];
        yield 'missing comma' => ['"other" "abc"', false];
        yield 'empty' => ['', false];
    }

    /** @dataProvider ifNoneMatch */
    #[DataProvider('ifNoneMatch')]
    public function testIfNoneMatch(string $header, bool $notModified): void
    {
        $plan = AssetResponse::plan(10, 'abc', 'bytes=1-2', $header);
        if ($notModified) {
            self::assertSame(
                ['status' => 304, 'headers' => ['ETag' => '"abc"', 'Accept-Ranges' => 'bytes'], 'offset' => 0,
                    'length' => 0],
                $plan
            );
        } else {
            self::assertSame(206, $plan['status']);
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function ifRange(): iterable
    {
        yield 'strong match' => ['"abc"', 206];
        yield 'strong match with spaces' => [' "abc" ', 206];
        yield 'other tag' => ['"old"', 200];
        yield 'weak tag' => ['W/"abc"', 200];
        yield 'unquoted' => ['abc', 200];
        yield 'date' => ['Wed, 21 Oct 2015 07:28:00 GMT', 200];
    }

    /** @dataProvider ifRange */
    #[DataProvider('ifRange')]
    public function testIfRange(string $header, int $status): void
    {
        self::assertSame($status, AssetResponse::plan(10, 'abc', 'bytes=0-1', null, $header)['status']);
    }

    public function testIfRangeDoesNotHideAnUnsatisfiableRangeWhenItFails(): void
    {
        self::assertSame(200, AssetResponse::plan(10, 'abc', 'bytes=20-', null, '"old"')['status']);
    }

    public function testEmptyResource(): void
    {
        self::assertSame(416, AssetResponse::plan(0, 'abc', 'bytes=0-')['status']);
        self::assertSame(
            ['status' => 200, 'headers' => ['ETag' => '"abc"', 'Accept-Ranges' => 'bytes', 'Content-Length' => '0'],
                'offset' => 0, 'length' => 0],
            AssetResponse::plan(0, 'abc')
        );
    }

    public function testHeadNeverSendsAPartialResponseOrBody(): void
    {
        self::assertSame(
            ['status' => 200, 'headers' => ['ETag' => '"a.b:c_d-1"', 'Accept-Ranges' => 'bytes',
                'Content-Length' => '10'], 'offset' => 0, 'length' => 0],
            AssetResponse::plan(10, 'a.b:c_d-1', 'bytes=0-1', null, null, true)
        );
        self::assertSame(304, AssetResponse::plan(10, 'abc', null, '"abc"', null, true)['status']);
    }

    /** @return iterable<string, array{int, string}> */
    public static function invalidArguments(): iterable
    {
        yield 'header injection' => [10, "bad\r\ntag"];
        yield 'quote' => [10, 'a"b'];
        yield 'empty tag' => [10, ''];
        yield 'trailing newline' => [10, "abc\n"];
        yield 'negative size' => [-1, 'abc'];
    }

    /** @dataProvider invalidArguments */
    #[DataProvider('invalidArguments')]
    public function testInvalidArguments(int $size, string $etag): void
    {
        $this->expectException(InvalidArgumentException::class);
        AssetResponse::plan($size, $etag);
    }

    public function testStreamsOnlyTheTailOfALargeSparseFile(): void
    {
        $stream = fopen($this->asset, 'wb');
        self::assertNotFalse($stream);
        fseek($stream, 200 * 1024 * 1024 - 4);
        fwrite($stream, 'tail');
        fclose($stream);

        $plan = AssetResponse::plan((int) filesize($this->asset), 'abc', 'bytes=-4');
        $peak = memory_get_peak_usage();
        ob_start();
        $sent = AssetResponse::stream($this->asset, $plan);
        self::assertSame('tail', ob_get_clean());
        self::assertTrue($sent);
        self::assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $peak);
    }

    public function testStreamsAMiddleRange(): void
    {
        // Longer than the chunks PHP copies a stream in.
        $bytes = str_repeat('0123456789', 10000);
        file_put_contents($this->asset, $bytes);
        ob_start();
        $sent = AssetResponse::stream($this->asset, AssetResponse::plan(100000, 'abc', 'bytes=3-70002'));
        self::assertSame(substr($bytes, 3, 70000), ob_get_clean());
        self::assertTrue($sent);
    }

    /** @return iterable<string, array{array{offset:int, length:int}, bool, string}> */
    public static function streams(): iterable
    {
        yield 'negative length' => [['offset' => 0, 'length' => -1], false, ''];
        yield 'negative offset' => [['offset' => -1, 'length' => 1], false, ''];
        yield 'no payload' => [['offset' => 0, 'length' => 0], true, ''];
        yield 'file truncated after planning' => [['offset' => 8, 'length' => 5], false, '89'];
        yield 'offset past the end' => [['offset' => 20, 'length' => 1], false, ''];
    }

    /**
     * @dataProvider streams
     * @param array{offset:int, length:int} $plan
     */
    #[DataProvider('streams')]
    public function testStreamFailures(array $plan, bool $result, string $output): void
    {
        file_put_contents($this->asset, '0123456789');
        ob_start();
        $sent = AssetResponse::stream($this->asset, $plan);
        self::assertSame($output, ob_get_clean());
        self::assertSame($result, $sent);
    }

    public function testHeadNeedsNoFile(): void
    {
        ob_start();
        $sent = AssetResponse::stream($this->asset . '-missing', ['offset' => 0, 'length' => 0]);
        self::assertSame('', ob_get_clean());
        self::assertTrue($sent);
    }

    public function testStreamReportsAMissingFile(): void
    {
        ob_start();
        $sent = AssetResponse::stream($this->asset . '-missing', ['offset' => 0, 'length' => 1]);
        self::assertSame('', ob_get_clean());
        self::assertFalse($sent);
    }
}
