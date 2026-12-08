<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaClient;

use InvalidArgumentException;
use SensitiveParameter;

final readonly class AuthSession
{
    public function __construct(
        public string $phone,
        public string $webId,
        #[SensitiveParameter] private string $token,
    ) {
        if (preg_match('/\A\+[1-9][0-9]{7,14}\z/D', $phone) !== 1
            || preg_match('/\A[a-z0-9_]{1,64}\z/iD', $webId) !== 1
            || $token === '' || strlen($token) > 4096) {
            throw new InvalidArgumentException('Invalid Eitaa session data.');
        }
    }

    public function token(): string
    {
        return $this->token;
    }

    public function __debugInfo(): array
    {
        return ['authenticated' => true];
    }
}
