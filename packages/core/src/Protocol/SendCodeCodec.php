<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaClient\Protocol;

use InvalidArgumentException;
use Ostaddehdari\EitaaClient\CodeChallenge;
use Ostaddehdari\EitaaClient\EitaaRpcException;
use UnexpectedValueException;

final class SendCodeCodec
{
    public const MAX_RESPONSE_BYTES = 1_048_576;

    private const INT_SEND_CODE = -1502141361;
    private const INT_CODE_SETTINGS = -557924733;
    private const INT_EITAA_OBJECT = 2059302893;
    private const INT_GZIP_PACKED = 812830625;
    private const INT_SENT_CODE = 1577067778;
    private const INT_RPC_ERROR = -994444869;

    public function encode(string $phone, int $apiId, string $apiHash, string $webId): string
    {
        $query = pack('V', self::INT_SEND_CODE)
            . self::bytes($phone)
            . pack('V', $apiId)
            . self::bytes($apiHash)
            . pack('VV', self::INT_CODE_SETTINGS, 0);

        return pack('V', self::INT_EITAA_OBJECT)
            . self::bytes('')
            . self::bytes($webId)
            . self::bytes($query)
            . pack('V', 133);
    }

    public function decode(string $response, string $phone, string $webId): CodeChallenge
    {
        for ($depth = 0; $depth < 5; ++$depth) {
            if (strlen($response) > self::MAX_RESPONSE_BYTES) {
                throw new UnexpectedValueException('Eitaa response exceeds the size limit.');
            }

            $reader = new TlReader($response);
            $type = $reader->int();

            if ($type === self::INT_SENT_CODE) {
                $result = $this->readChallenge($reader, $phone, $webId);
                $reader->finish();

                return $result;
            }

            if ($type === self::INT_RPC_ERROR) {
                $code = $reader->int();
                $description = $reader->bytes();
                $reader->finish();

                throw new EitaaRpcException($code, $description);
            }

            $response = match ($type) {
                self::INT_EITAA_OBJECT => $this->unwrap($reader),
                self::INT_GZIP_PACKED => $this->decompress($reader->bytes()),
                default => throw new UnexpectedValueException('Unknown Eitaa send-code response.'),
            };
            $reader->finish();
        }

        throw new UnexpectedValueException('Too many nested Eitaa response wrappers.');
    }

    private function readChallenge(TlReader $reader, string $phone, string $webId): CodeChallenge
    {
        $flags = $reader->int();
        [$delivery, $length] = match ($reader->int()) {
            1035688326 => ['app', $reader->int()],
            -1073693790 => ['sms', $reader->int()],
            1398007207 => ['call', $reader->int()],
            -1425815847 => ['flash_call', $this->skipPattern($reader)],
            default => throw new UnexpectedValueException('Unknown Eitaa code delivery type.'),
        };
        $phoneCodeHash = $reader->bytes();

        $nextDelivery = null;
        if (($flags & 2) !== 0) {
            $nextDelivery = match ($reader->int()) {
                1923290508 => 'sms',
                1948046307 => 'call',
                577556219 => 'flash_call',
                default => throw new UnexpectedValueException('Unknown Eitaa next delivery type.'),
            };
        }

        $timeout = ($flags & 4) !== 0 ? $reader->int() : null;
        if ($phoneCodeHash === '' || ($length !== null && $length <= 0) || ($timeout !== null && $timeout < 0)) {
            throw new UnexpectedValueException('Invalid Eitaa code challenge.');
        }

        return new CodeChallenge($phone, $webId, $phoneCodeHash, $delivery, $length, $nextDelivery, $timeout);
    }

    private function skipPattern(TlReader $reader): null
    {
        $reader->bytes();

        return null;
    }

    private function unwrap(TlReader $reader): string
    {
        $reader->bytes(); // Token
        $reader->bytes(); // Web ID
        $payload = $reader->bytes();
        $reader->int(); // Layer

        return $payload;
    }

    private function decompress(string $compressed): string
    {
        $decoded = @gzdecode($compressed, self::MAX_RESPONSE_BYTES);
        if ($decoded === false) {
            throw new UnexpectedValueException('Invalid or oversized compressed TL response.');
        }

        return $decoded;
    }

    private static function bytes(string $value): string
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
