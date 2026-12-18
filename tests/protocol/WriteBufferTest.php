<?php

namespace Bolt\tests\protocol;

use Bolt\connection\AConnection;
use Bolt\packstream\v1\Packer;
use Bolt\protocol\V5_8;
use PHPUnit\Framework\TestCase;

/**
 * Outgoing chunks are coalesced into fewer socket writes without changing the bytes on the wire.
 *
 * @link https://github.com/stefanak-michal/php-bolt-driver
 * @package Bolt\tests\protocol
 */
class WriteBufferTest extends TestCase
{
    private function recordingConnection(): AConnection
    {
        return new class extends AConnection {
            public array $writes = [];

            public function __construct(string $ip = "127.0.0.1", int $port = 7687, float $timeout = 15) {}

            public function connect(): bool
            {
                return true;
            }

            public function write(string $buffer): void
            {
                $this->writes[] = $buffer;
            }

            public function read(int $length = 2048): string
            {
                return '';
            }

            public function disconnect(): void {}
        };
    }

    /**
     * @return array{0: string, 1: int} wire bytes, number of write calls
     */
    private function send(int $bufferSize, array $params): array
    {
        $connection = $this->recordingConnection();
        $protocol = new V5_8($connection);
        $property = new \ReflectionProperty($protocol, 'writeBufferSize');
        $property->setValue($protocol, $bufferSize);

        $method = new \ReflectionMethod($protocol, 'write');
        $method->invoke($protocol, (new Packer())->pack(0x10, 'RETURN $x', ['x' => $params]));

        return [implode('', $connection->writes), count($connection->writes)];
    }

    public function testBufferingDoesNotChangeWireBytes(): void
    {
        // many tiny values plus one value bigger than a single 65535 chunk
        $params = [...range(1, 3000), str_repeat('a', 70000), 'last'];

        [$reference, $referenceWrites] = $this->send(0, $params);
        $this->assertGreaterThan(3000, $referenceWrites);

        foreach ([1, 512, 4096, 65536, 1048576] as $size) {
            [$bytes, $writes] = $this->send($size, $params);
            $this->assertSame($reference, $bytes, "buffer size $size");
            // a 1 byte buffer flushes every chunk, so it can only match the unbuffered count
            $size === 1
                ? $this->assertSame($referenceWrites, $writes)
                : $this->assertLessThan($referenceWrites, $writes, "buffer size $size");
        }
    }

    public function testBufferedMessageEndsWithEndMarker(): void
    {
        [$bytes, $writes] = $this->send(65536, [1, 2, 3]);
        $this->assertSame(1, $writes);
        $this->assertSame("\x00\x00", substr($bytes, -2));
    }
}
