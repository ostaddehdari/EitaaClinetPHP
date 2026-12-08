<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaClient;

use RuntimeException;

final class EitaaRpcException extends RuntimeException
{
    public readonly ?string $reason;

    public function __construct(int $rpcCode, string $description)
    {
        $this->reason = preg_match('/\A[A-Z][A-Z0-9]*(?:_[A-Z0-9]+)+\z/D', $description) === 1
            && strlen($description) <= 80 ? $description : null;
        parent::__construct('Eitaa rejected the send-code request.', $rpcCode);
    }
}
