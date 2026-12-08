<?php

declare(strict_types=1);

use Ostaddehdari\EitaaClient\EitaaClient;
use Ostaddehdari\EitaaClient\EitaaRpcException;
use Ostaddehdari\EitaaClient\Transport\TransportException;

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Run composer install in packages/core first.\n");
    exit(1);
}
require $autoload;

$apiId = filter_var(getenv('EITAA_API_ID'), FILTER_VALIDATE_INT);
$apiHash = getenv('EITAA_API_HASH');
if ($apiId === false || $apiHash === false) {
    fwrite(STDERR, "Set EITAA_API_ID and EITAA_API_HASH before running the example.\n");
    exit(1);
}

fwrite(STDERR, 'Phone number for your own Eitaa account, including +: ');
$phone = trim((string) fgets(STDIN));

try {
    $challenge = (new EitaaClient($apiId, $apiHash))->requestCode($phone);
    printf("Code requested via %s.\n", $challenge->delivery);
    if ($challenge->nextDelivery !== null) {
        printf("Next possible delivery: %s.\n", $challenge->nextDelivery);
    }
    if ($challenge->resendTimeout !== null) {
        printf("Server resend wait: %d seconds.\n", $challenge->resendTimeout);
    }
} catch (EitaaRpcException $error) {
    fprintf(STDERR, "Eitaa rejected the request (RPC %d).\n", $error->getCode());
    exit(1);
} catch (InvalidArgumentException | UnexpectedValueException | TransportException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
