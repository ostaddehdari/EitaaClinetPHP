<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaDashboard;

use Ostaddehdari\EitaaDashboard\Vendor\EitaaClient\Session\AuthenticatedCipher;
use RuntimeException;
use SensitiveParameter;

final class OptionStore
{
    public const NAME = 'ostaddehdari_eitaa_connection_v1';

    private readonly AuthenticatedCipher $cipher;
    private readonly string $lockName;

    public function __construct(#[SensitiveParameter] string $key)
    {
        global $wpdb;

        $scope = $wpdb->options . ':' . get_current_blog_id();
        $this->cipher = new AuthenticatedCipher($key, self::NAME . ':' . $scope);
        $this->lockName = 'eitaa:' . substr(hash('sha256', DB_NAME . ':' . $scope), 0, 56);
    }

    public function load(): array
    {
        $option = get_option(self::NAME, false);
        $default = ['session' => null, 'pending' => null, 'send_after' => 0];

        if ($option === false) {
            return $default;
        }
        if (!is_string($option) || strlen($option) > 48_000 || ($bytes = base64_decode($option, true)) === false) {
            throw new RuntimeException('Invalid dashboard state.');
        }

        $state = json_decode($this->cipher->open($bytes), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($state)) {
            throw new RuntimeException('Invalid dashboard state.');
        }

        return array_replace($default, $state);
    }

    public function save(array $state): void
    {
        $bytes = $this->cipher->seal(json_encode($state, JSON_THROW_ON_ERROR));
        if (!update_option(self::NAME, base64_encode($bytes), false)) {
            throw new RuntimeException('Could not save dashboard state.');
        }
    }

    public function locked(callable $operation): string
    {
        global $wpdb;

        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $this->lockName));
        if ($locked === null) {
            throw new RuntimeException('Database locking is unavailable.');
        }
        if ((string) $locked !== '1') {
            return 'busy';
        }

        try {
            return $operation();
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $this->lockName));
        }
    }
}
