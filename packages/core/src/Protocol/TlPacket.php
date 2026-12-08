<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaClient\Protocol;

use InvalidArgumentException;
use Ostaddehdari\EitaaClient\EitaaRpcException;
use UnexpectedValueException;

final class TlPacket
{
    public const MAX_RESPONSE_BYTES = 1_048_576;

    private const EITAA_OBJECT = 2059302893;
    private const GZIP_PACKED = 812830625;
    private const RPC_ERROR = -994444869;

    public static function wrap(string $query, string $webId, string $token = ''): string
    {
        return pack('V', self::EITAA_OBJECT)
            . self::bytes($token)
            . self::bytes($webId)
            . self::bytes($query)
            . pack('V', 133);
    }

    /** @return array{int, TlReader} */
    public static function response(string $response): array
    {
        for ($depth = 0; $depth < 5; ++$depth) {
            if (strlen($response) > self::MAX_RESPONSE_BYTES) {
                throw new UnexpectedValueException('Eitaa response exceeds the size limit.');
            }

            $reader = new TlReader($response);
            $type = $reader->int();

            if ($type === self::RPC_ERROR) {
                $code = $reader->int();
                $description = $reader->bytes();
                $reader->finish();

                throw new EitaaRpcException($code, $description);
            }

            if ($type === self::EITAA_OBJECT) {
                $reader->bytes(); // Token
                $reader->bytes(); // Web ID
                $response = $reader->bytes();
                $reader->int(); // Layer
            } elseif ($type === self::GZIP_PACKED) {
                $response = @gzdecode($reader->bytes(), self::MAX_RESPONSE_BYTES);
                if ($response === false) {
                    throw new UnexpectedValueException('Invalid or oversized compressed TL response.');
                }
            } else {
                return [$type, $reader];
            }

            $reader->finish();
        }

        throw new UnexpectedValueException('Too many nested Eitaa response wrappers.');
    }

    public static function bytes(string $value): string
    {
        $length = strlen($value);
        if ($length > 0xffffff) {
            throw new InvalidArgumentException('TL byte string is too long.');
        }

        $header = $length <= 253 ? chr($length) : "\xfe" . substr(pack('V', $length), 0, 3);
        $padding = (4 - (($length + strlen($header)) % 4)) % 4;

        return $header . $value . str_repeat("\0", $padding);
    }
}
