<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaClient\Session;

use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

final readonly class AuthenticatedCipher
{
    private const CIPHER = 'aes-256-gcm';
    private const NONCE_BYTES = 12;
    private const TAG_BYTES = 16;

    public function __construct(#[SensitiveParameter] private string $key, private string $context)
    {
        if (strlen($key) !== 32) {
            throw new InvalidArgumentException('The session key must be 32 bytes.');
        }
    }

    public function seal(#[SensitiveParameter] string $plaintext): string
    {
        $nonce = random_bytes(self::NONCE_BYTES);
        $tag = '';
        $ciphertext = openssl_encrypt(
            $plaintext,
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            $this->context,
            self::TAG_BYTES,
        );
        if ($ciphertext === false) {
            throw new RuntimeException('Could not encrypt the session.');
        }

        return $nonce . $tag . $ciphertext;
    }

    public function open(string $data): string
    {
        $bodyOffset = self::NONCE_BYTES + self::TAG_BYTES;
        if (strlen($data) < $bodyOffset) {
            throw new RuntimeException('Invalid encrypted session.');
        }

        $plaintext = openssl_decrypt(
            substr($data, $bodyOffset),
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            substr($data, 0, self::NONCE_BYTES),
            substr($data, self::NONCE_BYTES, self::TAG_BYTES),
            $this->context,
        );
        if ($plaintext === false) {
            throw new RuntimeException('Could not authenticate the saved session.');
        }

        return $plaintext;
    }

    public function __debugInfo(): array
    {
        return [];
    }
}
