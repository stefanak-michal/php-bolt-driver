<?php

namespace Bolt;

use Bolt\error\ConnectException;
use Bolt\error\BoltException;
use Bolt\protocol\AProtocol;
use Bolt\enum\{Signature, ServerState};
use Bolt\connection\IConnection;
use Bolt\helpers\CacheProvider;

/**
 * Main class Bolt
 * Bolt protocol library using TCP socket connection
 * Acts as factory which provides protocol class by requested version
 *
 * @author Michal Stefanak
 * @link https://github.com/stefanak-michal/php-bolt-driver
 * @package Bolt
 */
final class Bolt
{
    private array $protocolVersions = [];

    /**
     * Debug mode - print sent and received buffers as HEX
     * @deprecated Use PSR-3 compatible logger instead
     */
    public static bool $debug = false;

    public function __construct(private readonly IConnection $connection)
    {
        $this->setProtocolVersions('6.1.1', '5.8.8', '4.4.4');
    }

    /**
     * Connect via Connection, execute handshake on it, create and return protocol version class
     * @throws BoltException
     */
    public function build(): AProtocol
    {
        $protocol = null;

        try {
            if (!$this->connection->connect()) {
                throw new ConnectException('Connection failed');
            }

            $protocol = $this->persistentBuild();
            if (empty($protocol)) {
                $protocol = $this->normalBuild();
            }
        } catch (BoltException $e) {
            $this->connection->disconnect();
            throw $e;
        }

        if ($this->connection instanceof \Bolt\connection\PStreamSocket) {
            CacheProvider::get()->set(
                $this->connection->getIdentifier(),
                $protocol->getVersion(),
                strtotime('+15 minutes'),
            );
        }

        return $protocol;
    }

    /**
     * @throws BoltException
     */
    private function normalBuild(): AProtocol
    {
        $version = $this->handshake();

        $protocolClass = "\\Bolt\\protocol\\V" . str_replace('.', '_', $version);
        if (!class_exists($protocolClass)) {
            throw new ConnectException('Requested Protocol version (' . $version . ') not yet implemented');
        }

        $protocol = new $protocolClass($this->connection);
        $protocol->serverState = version_compare($version, '5.1', '>=')
            ? ServerState::NEGOTIATION
            : ServerState::CONNECTED;
        return $protocol;
    }

    private function persistentBuild(): ?AProtocol
    {
        if ($this->connection instanceof \Bolt\connection\PStreamSocket) {
            $version = CacheProvider::get()->get($this->connection->getIdentifier());
            if (empty($version)) {
                return null;
            }

            $protocolClass = "\\Bolt\\protocol\\V" . str_replace('.', '_', $version);
            if (!class_exists($protocolClass)) {
                throw new ConnectException('Requested Protocol version (' . $version . ') not yet implemented');
            }

            /** @var AProtocol $protocol */
            $protocol = new $protocolClass($this->connection);
            $protocol->serverState = ServerState::INTERRUPTED;

            if (
                method_exists($protocol, 'reset')
                && $protocol->reset()->getResponse()->signature !== Signature::SUCCESS
            ) {
                $this->connection->disconnect();
                $this->connection->connect();
                return null;
            }

            return $protocol;
        }
        return null;
    }

    public function setProtocolVersions(int|float|string ...$v): Bolt
    {
        $this->protocolVersions = array_slice($v, 0, 4);
        while (count($this->protocolVersions) < 4) {
            $this->protocolVersions[] = 0;
        }
        return $this;
    }

    #[\Deprecated]
    public function setPackStreamVersion(int $version = 1): Bolt
    {
        return $this;
    }

    /**
     * @link https://www.neo4j.com/docs/bolt/current/bolt/handshake/
     * @throws BoltException
     */
    private function handshake(): string
    {
        $this->connection->write(chr(0x60) . chr(0x60) . chr(0xb0) . chr(0x17) . $this->packProtocolVersions());

        $bytes = $this->connection->read(4);
        if ($bytes == 'HTTP') {
            throw new ConnectException(
                'Cannot to connect to Bolt service on '
                . $this->connection->getIp() . ':'
                . $this->connection->getPort()
                . ' (looks like HTTP)',
            );
        }
        $version = $this->unpackProtocolVersion($bytes);
        if (empty($version)) {
            throw new ConnectException('Wrong version');
        }

        return $version;
    }

    /**
     * Read and compose selected protocol version
     */
    private function unpackProtocolVersion(string $bytes): string
    {
        $result = [];

        foreach (mb_str_split($bytes, 1, '8bit') as $ch) {
            $result[] = unpack('C', $ch)[1] ?? 0;
        }

        while (count($result) > 0 && reset($result) == 0) {
            array_shift($result);
        }

        return implode('.', array_reverse($result));
    }

    /**
     * Pack requested protocol versions
     */
    private function packProtocolVersions(): string
    {
        $versions = [];

        foreach ($this->protocolVersions as $v) {
            if (is_int($v)) {
                $versions[] = pack('N', $v);
            } else {
                $split = explode('.', (string) $v);
                $split = array_reverse($split);
                while (count($split) < 4) {
                    array_unshift($split, 0);
                }
                foreach ($split as $s) {
                    $versions[] = pack('C', $s);
                }
            }
        }

        return implode('', $versions);
    }
}
