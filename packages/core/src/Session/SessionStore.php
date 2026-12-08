<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaClient\Session;

use Ostaddehdari\EitaaClient\AuthSession;

interface SessionStore
{
    public function load(): ?AuthSession;

    public function save(AuthSession $session): void;

    public function clear(): void;
}
