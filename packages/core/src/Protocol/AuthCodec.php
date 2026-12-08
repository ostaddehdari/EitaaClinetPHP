<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaClient\Protocol;

use Ostaddehdari\EitaaClient\AuthSession;
use Ostaddehdari\EitaaClient\CodeChallenge;
use SensitiveParameter;
use UnexpectedValueException;

final class AuthCodec
{
    private const SIGN_IN = -1126886015;
    private const GET_PASSWORD = 1418342645;
    private const CHECK_PASSWORD = -1987323361;
    private const GET_STATE = -304838614;
    private const LOG_OUT = 1461180992;

    private const AUTHORIZATION = -855308010;
    private const PASSWORD_SALT = -902187961;
    private const PASSWORD_SRP = 408623183;
    private const UPDATES_STATE = -1519637954;
    private const TOKEN_EXPIRED = -601545863;
    private const TRUE = -1720552011;

    public function signIn(CodeChallenge $challenge, #[SensitiveParameter] string $code): string
    {
        $query = pack('V', self::SIGN_IN)
            . TlPacket::bytes($challenge->phone)
            . TlPacket::bytes($challenge->phoneCodeHash)
            . TlPacket::bytes($code);

        return TlPacket::wrap($query, $challenge->webId);
    }

    public function passwordSaltRequest(CodeChallenge $challenge): string
    {
        return TlPacket::wrap(pack('V', self::GET_PASSWORD), $challenge->webId);
    }

    public function passwordSalt(string $response): string
    {
        [$type, $reader] = TlPacket::response($response);
        if ($type === self::PASSWORD_SRP) {
            throw new UnexpectedValueException('Eitaa returned an unsupported SRP password challenge.');
        }
        if ($type !== self::PASSWORD_SALT) {
            throw new UnexpectedValueException('Unknown Eitaa password challenge.');
        }

        $reader->int(); // Flags
        $salt = $reader->bytes();
        for ($field = 0; $field < 5; ++$field) {
            $reader->bytes();
        }
        $reader->finish();

        if ($salt === '') {
            throw new UnexpectedValueException('Eitaa returned an empty password salt.');
        }

        return $salt;
    }

    public function checkPassword(
        CodeChallenge $challenge,
        #[SensitiveParameter] string $code,
        #[SensitiveParameter] string $password,
        string $salt,
    ): string {
        $phone = $challenge->phone;
        // EitaaBun's password flow groups the Iranian phone number as +98 xxx xxx xxxx.
        if (preg_match('/\A(\+98)([0-9]{3})([0-9]{3})([0-9]{4})\z/D', $phone, $parts) === 1) {
            $phone = implode(' ', array_slice($parts, 1));
        }

        $query = pack('V', self::CHECK_PASSWORD)
            . TlPacket::bytes(hash('sha256', $salt . $password . $salt, true))
            . pack('V', 3)
            . TlPacket::bytes($code)
            . TlPacket::bytes($phone);

        return TlPacket::wrap($query, $challenge->webId);
    }

    public function authorization(string $response, CodeChallenge $challenge): AuthSession
    {
        [$type, $reader] = TlPacket::response($response);
        if ($type !== self::AUTHORIZATION) {
            throw new UnexpectedValueException('Eitaa did not return an existing account authorization.');
        }

        $reader->int(); // Authorization flags
        $token = $reader->bytes();
        $user = $reader->int();
        if ($user === 1073147056) {
            $reader->int(); // User flags
        } elseif ($user !== -742634630) {
            throw new UnexpectedValueException('Unknown Eitaa user constructor in authorization.');
        }
        $reader->skipLong(); // User ID
        // Remaining optional user profile fields are opaque to the session layer.

        if ($token === '' || strlen($token) > 4096) {
            throw new UnexpectedValueException('Invalid Eitaa authorization token.');
        }

        return new AuthSession($challenge->phone, $challenge->webId, $token);
    }

    public function statusRequest(AuthSession $session): string
    {
        return TlPacket::wrap(pack('V', self::GET_STATE), $session->webId, $session->token());
    }

    public function isActive(string $response): bool
    {
        [$type, $reader] = TlPacket::response($response);
        if ($type === self::TOKEN_EXPIRED) {
            $reader->finish();

            return false;
        }
        if ($type !== self::UPDATES_STATE) {
            throw new UnexpectedValueException('Unknown Eitaa session status response.');
        }

        for ($field = 0; $field < 5; ++$field) {
            $reader->int();
        }
        $reader->finish();

        return true;
    }

    public function logoutRequest(AuthSession $session): string
    {
        return TlPacket::wrap(pack('V', self::LOG_OUT), $session->webId, $session->token());
    }

    public function confirmLogout(string $response): void
    {
        [$type, $reader] = TlPacket::response($response);
        if ($type !== self::TRUE && $type !== self::TOKEN_EXPIRED) {
            throw new UnexpectedValueException('Eitaa did not confirm logout.');
        }
        $reader->finish();
    }
}
