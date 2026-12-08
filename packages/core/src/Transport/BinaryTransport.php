<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaClient\Transport;

interface BinaryTransport
{
    public function post(string $body): string;
}
