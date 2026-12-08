<?php

declare(strict_types=1);

use Ostaddehdari\EitaaClient\AuthSession;
use Ostaddehdari\EitaaClient\CodeChallenge;
use Ostaddehdari\EitaaClient\EitaaClient;
use Ostaddehdari\EitaaClient\EitaaRpcException;
use Ostaddehdari\EitaaClient\Session\EncryptedFileSessionStore;
use Ostaddehdari\EitaaClient\Transport\BinaryTransport;
use Ostaddehdari\EitaaClient\Transport\TransportException;

require dirname(__DIR__) . '/vendor/autoload.php';

function same(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Failed: ' . $label);
    }
}

function failure(string $type, callable $call): Throwable
{
    try {
        $call();
    } catch (Throwable $error) {
        if ($error instanceof $type) {
            return $error;
        }
        throw $error;
    }

    throw new RuntimeException('Expected ' . $type . '.');
}

$fixture = json_decode(file_get_contents(__DIR__ . '/fixtures/session.json'), true, flags: JSON_THROW_ON_ERROR);
$input = $fixture['input'];
$transport = new class implements BinaryTransport {
    public array $requests = [];
    public array $responses = [];

    public function post(string $body): string
    {
        $this->requests[] = bin2hex($body);
        $response = array_shift($this->responses);
        if ($response instanceof Throwable) {
            throw $response;
        }

        return hex2bin($response);
    }
};
$client = new EitaaClient(12345, str_repeat('a', 32), $transport);
$challenge = new CodeChallenge($input['phone'], $input['webId'], $input['phoneCodeHash'], 'app', 5, null, null);

$transport->responses = [$fixture['responses']['gzipAuthorization']];
$session = $client->verifyCode($challenge, $input['code']);
same($input['token'], $session->token(), 'session token');
same($input['phone'], $session->phone, 'session phone');
same($input['webId'], $session->webId, 'session web ID');
same([$fixture['requests']['signIn']], $transport->requests, 'code confirmation matches the reference');

foreach (['needsPassword' => 'SESSION_PASSWORD_NEEDED', 'expiredCode' => 'PHONE_CODE_EXPIRED', 'rateLimited' => 'FLOOD_WAIT_30'] as $response => $reason) {
    $transport->responses = [$fixture['responses'][$response]];
    $error = failure(EitaaRpcException::class, fn () => $client->verifyCode($challenge, $input['code']));
    same($reason, $error->reason, 'specific error for ' . $response);
}
failure(InvalidArgumentException::class, fn () => $client->verifyCode($challenge, 'wrong'));

$transport->requests = [];
$transport->responses = [$fixture['responses']['passwordSalt'], $fixture['responses']['authorization']];
$withPassword = $client->verifyPassword($challenge, $input['code'], $input['password']);
same($input['token'], $withPassword->token(), 'second-factor token');
same([$fixture['requests']['passwordSalt'], $fixture['requests']['password']], $transport->requests, 'second-factor requests match the reference');

$transport->responses = [$fixture['responses']['passwordSalt'], $fixture['responses']['invalidPassword']];
same('PASSWORD_HASH_INVALID', failure(EitaaRpcException::class, fn () => $client->verifyPassword($challenge, $input['code'], $input['password']))->reason, 'password rejection');

$transport->requests = [];
$transport->responses = [$fixture['responses']['status'], $fixture['responses']['expired'], $fixture['responses']['revoked']];
same(true, $client->checkSession($session), 'active session');
same(false, $client->checkSession($session), 'expired token');
same(false, $client->checkSession($session), 'revoked session');
same(array_fill(0, 3, $fixture['requests']['status']), $transport->requests, 'status checks match the reference');

$transport->responses = [new TransportException('Synthetic timeout.', 28)];
failure(TransportException::class, fn () => $client->checkSession($session));

$transport->requests = [];
$transport->responses = [$fixture['responses']['logout'], $fixture['responses']['logoutRejected']];
$client->logout($session);
failure(UnexpectedValueException::class, fn () => $client->logout($session));
same(array_fill(0, 2, $fixture['requests']['logout']), $transport->requests, 'logout matches the reference');

$directory = sys_get_temp_dir() . '/eitaa-session-test-' . bin2hex(random_bytes(8));
$file = $directory . '/session.bin';
$key = random_bytes(32);
$store = new EncryptedFileSessionStore($directory, $key);
try {
    same(null, $store->load(), 'initial storage is empty');
    $store->save($session);
    same(0600, fileperms($file) & 0777, 'file permissions');
    $ciphertext = file_get_contents($file);
    same(false, str_contains($ciphertext, $session->token()), 'plaintext token excluded');
    $reopened = new EncryptedFileSessionStore($directory, $key);
    same($session->token(), $reopened->load()->token(), 'saved session restored');
    failure(RuntimeException::class, fn () => (new EncryptedFileSessionStore($directory, random_bytes(32)))->load());

    $newSession = new AuthSession($input['phone'], $input['webId'], 'another-synthetic-token');
    $store->save($newSession);
    same($newSession->token(), $reopened->load()->token(), 'same file replaced atomically');
    $changed = file_get_contents($file);
    $changed[-1] = chr(ord($changed[-1]) ^ 1);
    file_put_contents($file, $changed);
    failure(RuntimeException::class, fn () => $reopened->load());
    $reopened->clear();
    $reopened->clear();
    same(null, $store->load(), 'session removed');
} finally {
    if (is_file($file)) {
        unlink($file);
    }
    rmdir($directory);
}

echo "Auth wire and encrypted session tests passed.\n";
