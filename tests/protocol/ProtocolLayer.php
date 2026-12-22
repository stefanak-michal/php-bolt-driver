<?php

namespace Bolt\tests\protocol;

use Bolt\protocol\Response;
use PHPUnit\Framework\TestCase;
use Bolt\connection\AConnection;
use Bolt\packstream\v1\Packer;
use Bolt\enum\Signature;

/**
 * Class ATest
 * @author Michal Stefanak
 * @link https://github.com/stefanak-michal/php-bolt-driver
 * @package Bolt\tests
 */
abstract class ProtocolLayer extends TestCase
{
    /**
     * Temporal buffer for packed message to be read
     */
    private static string $readBuffer = '';
    /**
     * Order of consecutive returns from "read" method calls
     */
    protected static array $readArray = [];
    /**
     * Internal pointer for "writeBuffer"
     */
    private static int $writeIndex = 0;
    /**
     * Expected write buffers or keep empty to skip verification.
     * When hits last item from buffer it resets and start from beginning.
     */
    protected static array $writeBuffer = [];

    private static Packer $packer;

    /**
     * Mock Socket class with "write" and "read" methods
     */
    protected function mockConnection(): AConnection
    {
        $mockBuilder = $this
            ->getMockBuilder(AConnection::class)
            ->disableOriginalConstructor();
        call_user_func(
            [$mockBuilder, method_exists($mockBuilder, 'onlyMethods') ? 'onlyMethods' : 'setMethods'],
            ['__construct', 'write', 'read', 'connect', 'disconnect'],
        );
        $connection = $mockBuilder->getMock();

        $connection
            ->method('write')
            ->with(
                $this->callback(function ($buffer) {
                    //skip write buffer check
                    if (empty(self::$writeBuffer)) {
                        return true;
                    }

                    //protocol coalesces chunks into larger writes, split them again to verify every chunk
                    $length = strlen($buffer);
                    for ($offset = 0; $offset < $length;) {
                        if ($offset + 2 > $length) {
                            return false;
                        }
                        $size = unpack('n', $buffer, $offset)[1];
                        if ($size === 0) { //end marker
                            $offset += 2;
                            continue;
                        }
                        if ($offset + 2 + $size > $length) {
                            return false;
                        }
                        $chunk = substr($buffer, $offset, $size + 2);
                        $offset += $size + 2;

                        $i = self::$writeIndex;
                        self::$writeIndex++;
                        if (self::$writeIndex >= count(self::$writeBuffer)) {
                            self::$writeIndex = 0;
                        }

                        //verify expected buffer
                        if (hex2bin(str_replace(' ', '', self::$writeBuffer[$i] ?? '')) !== $chunk) {
                            return false;
                        }
                    }

                    return true;
                }),
            );

        $connection
            ->method('read')
            ->will($this->returnCallback([$this, 'readCallback']));

        /** @var AConnection $connection */
        return $connection;
    }

    /**
     * Mocked Socket read method
     */
    public function readCallback(int $length = 2048): string
    {
        if (empty(self::$readBuffer)) {
            $params = array_shift(self::$readArray);
            $gen = self::$packer->pack(...$params);
            foreach ($gen as $s) {
                self::$readBuffer .= mb_strcut($s, 2, null, '8bit');
            }

            self::$readBuffer = pack('n', mb_strlen(self::$readBuffer, '8bit'))
                . self::$readBuffer
                . chr(0x00)
                . chr(0x00);
        }

        $output = mb_strcut(self::$readBuffer, 0, $length, '8bit');
        self::$readBuffer = mb_strcut(self::$readBuffer, mb_strlen($output, '8bit'), null, '8bit');
        return $output;
    }

    /**
     * Reset mockup AConnetion variables
     */
    protected function setUp(): void
    {
        self::$readBuffer = '';
        self::$readArray = [];
        self::$writeIndex = 0;
        self::$writeBuffer = [];

        self::$packer = new Packer();
    }

    protected function checkFailure(Response $response): void
    {
        $this->assertEquals(Signature::FAILURE, $response->signature);
        $this->assertEquals('some error message', $response->content['message']);
        $this->assertEquals('Neo.ClientError.Statement.SyntaxError', $response->content['code']);
    }
}
