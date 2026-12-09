<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaDashboard;

use Ostaddehdari\EitaaDashboard\Vendor\EitaaClient\AuthSession;
use Ostaddehdari\EitaaDashboard\Vendor\EitaaClient\CodeChallenge;
use Ostaddehdari\EitaaDashboard\Vendor\EitaaClient\EitaaClient;
use Ostaddehdari\EitaaDashboard\Vendor\EitaaClient\EitaaRpcException;
use SensitiveParameter;

final readonly class Connection
{
    private const CHALLENGE_LIFETIME = 600;
    private const SEND_COOLDOWN = 60;
    private const MAX_ATTEMPTS = 5;
    private const DIGITS = [
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
    ];

    public function __construct(private EitaaClient $client, private OptionStore $store)
    {
    }

    public function dispatch(
        string $operation,
        int $userId,
        string $id,
        string $phone,
        #[SensitiveParameter] string $code,
        #[SensitiveParameter] string $password,
    ): string {
        return $this->store->locked(function () use ($operation, $userId, $id, $phone, $code, $password): string {
            $state = $this->store->load();
            if ($state['pending'] !== null && $state['pending']['expires'] <= time()) {
                $state['pending'] = null;
                $this->store->save($state);
            }

            if ($state['session'] !== null) {
                return match ($operation) {
                    'status', 'disconnect', 'forget' => $this->manageSession($state, $operation),
                    default => 'stale',
                };
            }

            return match ($operation) {
                'send' => $this->send($state, $userId, $phone),
                'verify', 'password', 'cancel' => $this->handlePending($state, $operation, $userId, $id, $code, $password),
                default => 'stale',
            };
        });
    }

    private function send(array $state, int $userId, string $phone): string
    {
        $phone = str_replace([' ', '-', '(', ')'], '', strtr(trim($phone), self::DIGITS));
        if (str_starts_with($phone, '00')) {
            $phone = '+' . substr($phone, 2);
        } elseif (preg_match('/\A09[0-9]{9}\z/', $phone) === 1) {
            $phone = '+98' . substr($phone, 1);
        }
        if (preg_match('/\A\+[1-9][0-9]{7,14}\z/', $phone) !== 1) {
            return 'invalid_phone';
        }

        $now = time();
        if ($state['send_after'] > $now) {
            return 'cooldown';
        }

        $state['pending'] = null;
        $state['send_after'] = $now + self::SEND_COOLDOWN;
        $this->store->save($state);

        try {
            $challenge = $this->client->requestCode($phone);
        } catch (EitaaRpcException $error) {
            return $this->rpcFailure($error, $state);
        }

        $now = time();
        $state['send_after'] = $now + max(self::SEND_COOLDOWN, $challenge->resendTimeout ?? 0);
        $state['pending'] = [
            'id' => bin2hex(random_bytes(16)),
            'owner' => $userId,
            'expires' => $now + self::CHALLENGE_LIFETIME,
            'attempts' => 0,
            'retry_after' => 0,
            'step' => 'verify',
            'phone' => $challenge->phone,
            'web' => $challenge->webId,
            'hash' => base64_encode($challenge->phoneCodeHash),
            'delivery' => $challenge->delivery,
            'length' => $challenge->codeLength,
        ];
        $this->store->save($state);

        return 'sent';
    }

    private function handlePending(
        array $state,
        string $operation,
        int $userId,
        string $id,
        #[SensitiveParameter] string $code,
        #[SensitiveParameter] string $password,
    ): string {
        $pending = $state['pending'];
        if ($pending === null || $pending['owner'] !== $userId || !hash_equals($pending['id'], $id)) {
            return 'stale';
        }

        if ($operation === 'cancel') {
            $state['pending'] = null;
            $this->store->save($state);

            return 'cancelled';
        }
        if ($operation !== $pending['step']) {
            return 'stale';
        }
        if (($pending['retry_after'] ?? 0) > time()) {
            return 'cooldown';
        }
        if ($pending['attempts'] >= self::MAX_ATTEMPTS) {
            return 'attempts';
        }

        $code = strtr(trim($code), self::DIGITS);
        if (preg_match('/\A[0-9]{1,32}\z/', $code) !== 1 || ($pending['length'] !== null && strlen($code) !== $pending['length'])) {
            return 'invalid_code';
        }
        if ($operation === 'password' && ($password === '' || strlen($password) > 4096)) {
            return 'invalid_password';
        }

        ++$state['pending']['attempts'];
        $this->store->save($state);
        $challenge = new CodeChallenge(
            $pending['phone'],
            $pending['web'],
            base64_decode($pending['hash'], true),
            $pending['delivery'],
            $pending['length'],
            null,
            null,
        );

        try {
            $session = $operation === 'verify'
                ? $this->client->verifyCode($challenge, $code)
                : $this->client->verifyPassword($challenge, $code, $password);
        } catch (EitaaRpcException $error) {
            if ($operation === 'verify' && $error->reason === 'SESSION_PASSWORD_NEEDED') {
                $state['pending']['step'] = 'password';
                $state['pending']['attempts'] = 0;
                $this->store->save($state);

                return 'password_required';
            }
            if ($error->reason === 'PHONE_CODE_EXPIRED') {
                $state['pending'] = null;
                $this->store->save($state);
            }

            return $this->rpcFailure($error, $state);
        }

        $state['pending'] = null;
        $state['session'] = [
            'phone' => $session->phone,
            'web' => $session->webId,
            'token' => base64_encode($session->token()),
            'checked' => time(),
            'status' => 'active',
        ];
        $this->store->save($state);

        return 'connected';
    }

    private function manageSession(array $state, string $operation): string
    {
        $saved = $state['session'];
        $session = new AuthSession($saved['phone'], $saved['web'], base64_decode($saved['token'], true));

        if ($operation === 'forget') {
            $state['session'] = null;
            $this->store->save($state);

            return 'forgotten';
        }
        if ($operation === 'disconnect') {
            try {
                $this->client->logout($session);
            } catch (\RuntimeException) {
                return 'disconnect_failed';
            }
            $state['session'] = null;
            $this->store->save($state);

            return 'disconnected';
        }

        $active = $this->client->checkSession($session);
        $state['session']['status'] = $active ? 'active' : 'expired';
        $state['session']['checked'] = time();
        $this->store->save($state);

        return $active ? 'active' : 'expired';
    }

    private function rpcFailure(EitaaRpcException $error, array $state): string
    {
        if ($error->reason !== null && preg_match('/\AFLOOD_WAIT_([0-9]+)\z/', $error->reason, $match) === 1) {
            $retryAfter = time() + max(self::SEND_COOLDOWN, min(31_536_000, (int) $match[1]));
            $state['send_after'] = max($state['send_after'], $retryAfter);
            if ($state['pending'] !== null) {
                $state['pending']['retry_after'] = $retryAfter;
            }
            $this->store->save($state);

            return 'cooldown';
        }

        return match ($error->reason) {
            'PHONE_NUMBER_INVALID' => 'invalid_phone',
            'PHONE_CODE_INVALID', 'PHONE_CODE_EMPTY' => 'invalid_code',
            'PHONE_CODE_EXPIRED' => 'code_expired',
            'PASSWORD_HASH_INVALID' => 'invalid_password',
            default => 'rejected',
        };
    }
}
