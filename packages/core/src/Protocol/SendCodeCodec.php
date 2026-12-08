<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaClient\Protocol;

use Ostaddehdari\EitaaClient\CodeChallenge;
use UnexpectedValueException;

final class SendCodeCodec
{
    public const MAX_RESPONSE_BYTES = TlPacket::MAX_RESPONSE_BYTES;

    private const INT_SEND_CODE = -1502141361;
    private const INT_CODE_SETTINGS = -557924733;
    private const INT_SENT_CODE = 1577067778;

    public function encode(string $phone, int $apiId, string $apiHash, string $webId): string
    {
        $query = pack('V', self::INT_SEND_CODE)
            . TlPacket::bytes($phone)
            . pack('V', $apiId)
            . TlPacket::bytes($apiHash)
            . pack('VV', self::INT_CODE_SETTINGS, 0);

        return TlPacket::wrap($query, $webId);
    }

    public function decode(string $response, string $phone, string $webId): CodeChallenge
    {
        [$type, $reader] = TlPacket::response($response);
        if ($type !== self::INT_SENT_CODE) {
            throw new UnexpectedValueException('Unknown Eitaa send-code response.');
        }

        $challenge = $this->readChallenge($reader, $phone, $webId);
        $reader->finish();

        return $challenge;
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
}
