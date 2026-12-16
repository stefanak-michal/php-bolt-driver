<?php

namespace Bolt\tests\packstream\v1_1;

use Bolt\error\UnpackException;
use Bolt\packstream\v1_1\Unpacker;
use Bolt\packstream\v1_1\Uuid;
use PHPUnit\Framework\TestCase;

class UnpackerTest extends TestCase
{
    /**
     * @dataProvider truncatedUuidPayloadProvider
     */
    public function testTruncatedUuidPayloadThrowsUnpackException(int $length): void
    {
        $this->expectException(UnpackException::class);

        (new Unpacker())->unpack(chr(0xE0) . str_repeat("\x00", $length));
    }

    public function truncatedUuidPayloadProvider(): array
    {
        return array_map(static fn(int $length): array => [$length], range(0, 15));
    }

    public function testUnpacksUuidAndFollowingValue(): void
    {
        $uuid = new Uuid('4288f64c-fcfa-432d-8535-c0d3a32b7d04');

        $output = (new Unpacker())->unpack(
            chr(0x92)
            . chr(0xE0)
            . hex2bin('4288f64cfcfa432d8535c0d3a32b7d04')
            . chr(42),
        );

        $this->assertEquals($uuid, $output[0]);
        $this->assertSame(42, $output[1]);
    }

    public function testTruncatedUuidInsideListThrowsUnpackException(): void
    {
        $this->expectException(UnpackException::class);

        (new Unpacker())->unpack(chr(0x91) . chr(0xE0) . str_repeat("\x00", 15));
    }

    public function testNullMarkerInTruncatedListReturnsNull(): void
    {
        $this->assertSame([null], (new Unpacker())->unpack(chr(0x91)));
    }
}
