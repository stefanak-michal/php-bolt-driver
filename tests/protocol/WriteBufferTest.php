<?php

namespace Bolt\tests\protocol;

use Bolt\connection\AConnection;
use Bolt\packstream\IPackListGenerator;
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
    private function send(int $bufferSize, mixed $params): array
    {
        $connection = $this->recordingConnection();
        $protocol = (new V5_8($connection))->setWriteBufferSize($bufferSize);
        $protocol->run('RETURN $x', ['x' => $params]);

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

    public function testNegativeBufferSizeIsClampedToZero(): void
    {
        $params = range(1, 100);
        [$unbufferedBytes, $unbufferedWrites] = $this->send(0, $params);
        [$negativeBytes, $negativeWrites] = $this->send(-1024, $params);

        $this->assertSame($unbufferedBytes, $negativeBytes);
        $this->assertSame($unbufferedWrites, $negativeWrites);
    }

    public function testLazyGeneratorFlushesDuringIteration(): void
    {
        $totalItems = 500;
        $payload = str_repeat('x', 100);

        $makeGenerator = static function (?AConnection $conn = null) use ($totalItems, $payload): IPackListGenerator {
            return new class ($totalItems, $payload, $conn) implements IPackListGenerator {
                private int $index = 0;
                public int $writesDuringIteration = 0;

                public function __construct(
                    private readonly int $total,
                    private readonly string $item,
                    private readonly ?AConnection $conn,
                ) {}

                public function current(): string
                {
                    return $this->item;
                }

                public function key(): int
                {
                    return $this->index;
                }

                public function next(): void
                {
                    $this->index++;
                    if ($this->conn !== null && $this->index < $this->total) {
                        $this->writesDuringIteration = max($this->writesDuringIteration, count($this->conn->writes));
                    }
                }

                public function valid(): bool
                {
                    return $this->index < $this->total;
                }

                public function rewind(): void
                {
                    $this->index = 0;
                }

                public function count(): int
                {
                    return $this->total;
                }
            };
        };

        // Reference unbuffered bytes
        [$referenceBytes, $referenceWrites] = $this->send(0, $makeGenerator());

        // Buffered with 4 KiB threshold: ~50 KiB payload should flush multiple times before iteration finishes
        $connection = $this->recordingConnection();
        $generator = $makeGenerator($connection);
        (new V5_8($connection))
            ->setWriteBufferSize(4096)
            ->run('RETURN $x', ['x' => $generator]);

        $this->assertSame($referenceBytes, implode('', $connection->writes));
        $this->assertGreaterThan(1, $generator->writesDuringIteration);
        $this->assertLessThan($referenceWrites, count($connection->writes));
    }
}
