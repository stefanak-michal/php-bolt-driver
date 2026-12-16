<?php

namespace Bolt\packstream\v1_1;

use Bolt\error\UnpackException;

/**
 * Class Unpacker of PackStream version 1.1
 *
 * @author Michal Stefanak
 * @link https://github.com/stefanak-michal/php-bolt-driver
 * @package Bolt\packstream\v1_1
 */
class Unpacker extends \Bolt\packstream\v1\Unpacker
{
    protected function unpackValue(?int $marker): mixed
    {
        if (is_int($marker)) {
            $output = $this->unpackUuid($marker);
            if ($output !== null) {
                return $output;
            }
        }
        return parent::unpackValue($marker);
    }

    private function unpackUuid(int $marker): ?Uuid
    {
        if ($marker == 0xE0) {
            $bytes = $this->next(16);
            if (strlen($bytes) !== 16) {
                throw new UnpackException('Invalid UUID length');
            }
            $hex = bin2hex($bytes);
            return new Uuid(
                substr($hex, 0, 8)
                . '-' . substr($hex, 8, 4)
                . '-' . substr($hex, 12, 4)
                . '-' . substr($hex, 16, 4)
                . '-' . substr($hex, 20, 12),
            );
        }

        return null;
    }
}
