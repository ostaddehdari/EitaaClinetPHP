<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaClient;

final readonly class CodeChallenge
{
    public function __construct(
        public string $phone,
        public string $webId,
        public string $phoneCodeHash,
        public string $delivery,
        public ?int $codeLength,
        public ?string $nextDelivery,
        public ?int $resendTimeout,
    ) {
    }
}
