<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaClient;

use InvalidArgumentException;
use Ostaddehdari\EitaaClient\Protocol\AuthCodec;
use Ostaddehdari\EitaaClient\Protocol\SendCodeCodec;
use Ostaddehdari\EitaaClient\Transport\BinaryTransport;
use Ostaddehdari\EitaaClient\Transport\CurlTransport;
use SensitiveParameter;

final class EitaaClient
{
    private readonly SendCodeCodec $codec;
    private readonly AuthCodec $auth;

    public function __construct(
        private readonly int $apiId,
        #[SensitiveParameter] private readonly string $apiHash,
        private readonly BinaryTransport $transport = new CurlTransport(),
    ) {
        if ($apiId <= 0 || $apiId > 0x7fffffff || preg_match('/\A[a-f0-9]{32}\z/iD', $apiHash) !== 1) {
            throw new InvalidArgumentException('A valid Eitaa API ID and hash are required.');
        }

        $this->codec = new SendCodeCodec();
        $this->auth = new AuthCodec();
    }

    public function requestCode(string $phone, ?string $webId = null): CodeChallenge
    {
        if (preg_match('/\A\+[1-9][0-9]{7,14}\z/D', $phone) !== 1) {
            throw new InvalidArgumentException('Use a phone number in international format, including +.');
        }

        $webId ??= $this->makeWebId();
        if (preg_match('/\A[a-z0-9_]{1,64}\z/iD', $webId) !== 1) {
            throw new InvalidArgumentException('Invalid Eitaa web ID.');
        }

        $request = $this->codec->encode($phone, $this->apiId, $this->apiHash, $webId);
        $response = $this->transport->post($request);

        return $this->codec->decode($response, $phone, $webId);
    }

    /**
     * EitaaRpcException::reason is SESSION_PASSWORD_NEEDED when the account needs its second factor.
     */
    public function verifyCode(CodeChallenge $challenge, #[SensitiveParameter] string $code): AuthSession
    {
        $this->validateCode($challenge, $code);
        $response = $this->transport->post($this->auth->signIn($challenge, $code));

        return $this->auth->authorization($response, $challenge);
    }

    public function verifyPassword(
        CodeChallenge $challenge,
        #[SensitiveParameter] string $code,
        #[SensitiveParameter] string $password,
    ): AuthSession {
        $this->validateCode($challenge, $code);
        if ($password === '' || strlen($password) > 4096) {
            throw new InvalidArgumentException('Invalid Eitaa password length.');
        }

        $saltResponse = $this->transport->post($this->auth->passwordSaltRequest($challenge));
        $salt = $this->auth->passwordSalt($saltResponse);
        $response = $this->transport->post($this->auth->checkPassword($challenge, $code, $password, $salt));

        return $this->auth->authorization($response, $challenge);
    }

    public function checkSession(AuthSession $session): bool
    {
        try {
            return $this->auth->isActive($this->transport->post($this->auth->statusRequest($session)));
        } catch (EitaaRpcException $error) {
            if ($this->isRejectedSession($error)) {
                return false;
            }
            throw $error;
        }
    }

    public function logout(AuthSession $session): void
    {
        try {
            $this->auth->confirmLogout($this->transport->post($this->auth->logoutRequest($session)));
        } catch (EitaaRpcException $error) {
            if (!$this->isRejectedSession($error)) {
                throw $error;
            }
        }
    }

    private function validateCode(CodeChallenge $challenge, #[SensitiveParameter] string $code): void
    {
        if (preg_match('/\A[0-9]{1,32}\z/D', $code) !== 1
            || ($challenge->codeLength !== null && strlen($code) !== $challenge->codeLength)) {
            throw new InvalidArgumentException('Invalid Eitaa verification code format.');
        }
    }

    private function isRejectedSession(EitaaRpcException $error): bool
    {
        return in_array($error->reason, ['AUTH_KEY_UNREGISTERED', 'SESSION_REVOKED', 'SESSION_EXPIRED', 'TOKEN_EXPIRED'], true);
    }

    private function makeWebId(): string
    {
        $format = 'aaaaaaaa999aa9a';
        $id = '';
        foreach (str_split($format) as $character) {
            $id .= $character === 'a' ? chr(random_int(97, 122)) : (string) random_int(0, 9);
        }

        return $id . '__web';
    }
}
