<?php

declare(strict_types=1);

use Ostaddehdari\EitaaClient\EitaaClient;
use Ostaddehdari\EitaaClient\EitaaRpcException;
use Ostaddehdari\EitaaClient\Protocol\SendCodeCodec;
use Ostaddehdari\EitaaClient\Protocol\TlReader;
use Ostaddehdari\EitaaClient\Transport\BinaryTransport;

require dirname(__DIR__) . '/vendor/autoload.php';

function expectSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($message);
    }
}

function expectFailure(string $type, callable $operation): Throwable
{
    try {
        $operation();
    } catch (Throwable $error) {
        if ($error instanceof $type) {
            return $error;
        }
        throw $error;
    }

    throw new RuntimeException('Expected ' . $type . '.');
}

$fixture = json_decode(file_get_contents(__DIR__ . '/fixtures/send-code.json'), true, flags: JSON_THROW_ON_ERROR);
$input = $fixture['input'];
$transport = new class implements BinaryTransport {
    public string $request = '';
    public string $response = '';

    public function post(string $body): string
    {
        $this->request = $body;

        return $this->response;
    }
};

$client = new EitaaClient($input['apiId'], $input['apiHash'], $transport);

foreach (['plain', 'wrapped', 'compressed', 'minimal'] as $format) {
    $transport->response = hex2bin($fixture['responses'][$format]);
    $challenge = $client->requestCode($input['phone'], $input['webId']);
    expectSame($fixture['request'], bin2hex($transport->request), 'Request differs from the reference bytes.');
    expectSame($input['phone'], $challenge->phone, 'Wrong phone in challenge.');
    expectSame($input['webId'], $challenge->webId, 'Wrong web ID in challenge.');
    expectSame('synthetic-hash', $challenge->phoneCodeHash, 'Wrong phone code hash.');
    expectSame('sms', $challenge->delivery, 'Wrong code delivery.');
    expectSame(5, $challenge->codeLength, 'Wrong code length.');
    expectSame($format === 'minimal' ? null : 'call', $challenge->nextDelivery, 'Wrong next delivery.');
    expectSame($format === 'minimal' ? null : 45, $challenge->resendTimeout, 'Wrong resend wait.');
}

$generatedId = $client->requestCode($input['phone'])->webId;
expectSame(1, preg_match('/\A[a-z]{8}[0-9]{3}[a-z]{2}[0-9][a-z]__web\z/', $generatedId), 'Wrong generated web ID format.');

$transport->response = hex2bin($fixture['responses']['invalid']);
$error = expectFailure(EitaaRpcException::class, fn () => $client->requestCode($input['phone']));
expectSame(400, $error->getCode(), 'Wrong Eitaa error code.');
expectSame('PHONE_NUMBER_INVALID', $error->reason, 'Wrong Eitaa error reason.');

$plain = hex2bin($fixture['responses']['plain']);
foreach (['', "\xff\xff\xff\xff", $plain . "\0", substr($plain, 0, -1)] as $badResponse) {
    $transport->response = $badResponse;
    expectFailure(UnexpectedValueException::class, fn () => $client->requestCode($input['phone']));
}

$transport->response = str_repeat("\0", SendCodeCodec::MAX_RESPONSE_BYTES + 1);
expectFailure(UnexpectedValueException::class, fn () => $client->requestCode($input['phone']));
expectFailure(InvalidArgumentException::class, fn () => $client->requestCode('12345'));
expectFailure(InvalidArgumentException::class, fn () => $client->requestCode($input['phone'], 'invalid/identifier'));

$largeField = new TlReader("\xfe\xfe\0\0" . str_repeat('x', 254) . "\0\0");
expectSame(str_repeat('x', 254), $largeField->bytes(), 'Wrong long TL byte-string decoding.');
$largeField->finish();
expectFailure(UnexpectedValueException::class, fn () => (new TlReader("\xff\0\0\0"))->bytes());

echo "Send-code wire fixture tests passed.\n";
