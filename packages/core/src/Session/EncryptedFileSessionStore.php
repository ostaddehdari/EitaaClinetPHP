<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaClient\Session;

use InvalidArgumentException;
use Ostaddehdari\EitaaClient\AuthSession;
use RuntimeException;
use SensitiveParameter;

final class EncryptedFileSessionStore implements SessionStore
{
    private const MAGIC = "EitaaSession1\0";
    private const CIPHER = 'aes-256-gcm';
    private const NONCE_BYTES = 12;
    private const TAG_BYTES = 16;
    private const MAX_FILE_BYTES = 32_768;
    private readonly string $path;

    public function __construct(
        private readonly string $directory,
        #[SensitiveParameter] private readonly string $key,
    ) {
        if (strlen($key) !== 32) {
            throw new InvalidArgumentException('The session key must be 32 bytes.');
        }

        if (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory)) {
            throw new RuntimeException('Could not create the private session directory.');
        }
        $permissions = fileperms($directory);
        if (is_link($directory) || $permissions === false || ($permissions & 0077) !== 0) {
            throw new RuntimeException('The session directory must be private (mode 0700).');
        }

        $this->path = rtrim($directory, '/') . '/session.bin';
    }

    public function load(): ?AuthSession
    {
        clearstatcache(true, $this->path);
        if (is_link($this->path)) {
            throw new RuntimeException('Unexpected session file type.');
        }
        if (!file_exists($this->path)) {
            return null;
        }
        if (!is_file($this->path)) {
            throw new RuntimeException('Unexpected session file type.');
        }

        $data = @file_get_contents($this->path, false, null, 0, self::MAX_FILE_BYTES + 1);
        $nonceOffset = strlen(self::MAGIC);
        $tagOffset = $nonceOffset + self::NONCE_BYTES;
        $bodyOffset = $tagOffset + self::TAG_BYTES;
        if ($data === false || strlen($data) > self::MAX_FILE_BYTES || !str_starts_with($data, self::MAGIC)
            || strlen($data) <= $bodyOffset) {
            throw new RuntimeException('Invalid session file.');
        }

        $nonce = substr($data, $nonceOffset, self::NONCE_BYTES);
        $tag = substr($data, $tagOffset, self::TAG_BYTES);
        $json = openssl_decrypt(substr($data, $bodyOffset), self::CIPHER, $this->key, OPENSSL_RAW_DATA, $nonce, $tag, self::MAGIC);
        if ($json === false) {
            throw new RuntimeException('Could not authenticate the saved session.');
        }

        $session = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($session) || !is_string($session['phone'] ?? null)
            || !is_string($session['web_id'] ?? null) || !is_string($session['token'] ?? null)) {
            throw new RuntimeException('Invalid saved session structure.');
        }
        $token = base64_decode($session['token'], true);
        if ($token === false) {
            throw new RuntimeException('Invalid saved session token.');
        }

        return new AuthSession($session['phone'], $session['web_id'], $token);
    }

    public function save(AuthSession $session): void
    {
        $json = json_encode([
            'phone' => $session->phone,
            'web_id' => $session->webId,
            'token' => base64_encode($session->token()),
        ], JSON_THROW_ON_ERROR);
        $nonce = random_bytes(self::NONCE_BYTES);
        $tag = '';
        $encrypted = openssl_encrypt($json, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $nonce, $tag, self::MAGIC, self::TAG_BYTES);
        if ($encrypted === false) {
            throw new RuntimeException('Could not encrypt the session.');
        }
        $data = self::MAGIC . $nonce . $tag . $encrypted;

        $temporary = @tempnam($this->directory, '.session-');
        if ($temporary === false) {
            throw new RuntimeException('Could not create a temporary session file.');
        }

        try {
            if (!@chmod($temporary, 0600) || @file_put_contents($temporary, $data) !== strlen($data)
                || !@rename($temporary, $this->path)) {
                throw new RuntimeException('Could not save the session atomically.');
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    public function clear(): void
    {
        clearstatcache(true, $this->path);
        if (!@unlink($this->path) && (file_exists($this->path) || is_link($this->path))) {
            throw new RuntimeException('Could not remove the saved session.');
        }
    }

    public function __debugInfo(): array
    {
        return [];
    }
}
