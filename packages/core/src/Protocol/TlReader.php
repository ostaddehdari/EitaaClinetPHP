<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaClient\Protocol;

use UnexpectedValueException;

final class TlReader
{
    private int $offset = 0;

    public function __construct(private readonly string $data)
    {
    }

    public function int(): int
    {
        $value = unpack('V', $this->read(4))[1];

        return $value > 0x7fffffff ? $value - 0x100000000 : $value;
    }

    public function bytes(): string
    {
        $length = ord($this->read(1));
        $headerLength = 1;

        if ($length === 254) {
            $length = unpack('V', $this->read(3) . "\0")[1];
            $headerLength = 4;
        } elseif ($length === 255) {
            throw new UnexpectedValueException('Invalid TL byte-string length marker.');
        }

        $value = $this->read($length);
        $this->read((4 - (($length + $headerLength) % 4)) % 4);

        return $value;
    }

    public function skipLong(): void
    {
        $this->read(8);
    }

    public function finish(): void
    {
        if ($this->offset !== strlen($this->data)) {
            throw new UnexpectedValueException('Unexpected trailing TL response bytes.');
        }
    }

    private function read(int $length): string
    {
        if ($length > strlen($this->data) - $this->offset) {
            throw new UnexpectedValueException('Truncated TL response.');
        }

        $value = substr($this->data, $this->offset, $length);
        $this->offset += $length;

        return $value;
    }
}
