<?php

declare(strict_types=1);

use Ostaddehdari\EitaaClient\EitaaClient;
use Ostaddehdari\EitaaClient\EitaaRpcException;
use Ostaddehdari\EitaaClient\Session\EncryptedFileSessionStore;

function promptSecret(string $label): string
{
    $process = proc_open(
        ['bash', '-c', 'IFS= read -rsp "$1" secret && printf "\\n" >&2 && printf "%s" "$secret"', '--', $label],
        [0 => STDIN, 1 => ['pipe', 'w'], 2 => STDERR],
        $pipes,
    );

    if (!is_resource($process)) {
        throw new RuntimeException('A terminal and Bash are required to read the code or password.');
    }
    $secret = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($process) !== 0 || $secret === false) {
        throw new RuntimeException('Secret input was interrupted.');
    }

    return $secret;
}

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "Run composer install in packages/core first.\n");
    exit(1);
}
require $autoload;

$operation = $argv[1] ?? '';
if (!in_array($operation, ['login', 'status', 'logout'], true)) {
    fwrite(STDERR, "Usage: php packages/core/examples/session.php login|status|logout\n");
    exit(2);
}

$apiId = filter_var(getenv('EITAA_API_ID'), FILTER_VALIDATE_INT);
$apiHash = getenv('EITAA_API_HASH');
$key = base64_decode((string) getenv('EITAA_SESSION_KEY'), true);
$directory = getenv('EITAA_SESSION_DIR');

if ($apiId === false || $apiHash === false || $key === false || $directory === false || $directory === '') {
    fwrite(STDERR, "Set EITAA_API_ID, EITAA_API_HASH, EITAA_SESSION_KEY and EITAA_SESSION_DIR.\n");
    exit(1);
}

try {
    $client = new EitaaClient($apiId, $apiHash);
    $store = new EncryptedFileSessionStore($directory, $key);
    $lock = @fopen($directory . '/session.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Another session operation is in progress, or the lock is unavailable.');
    }

    $session = $store->load();
    if ($operation === 'login') {
        if ($session !== null) {
            throw new RuntimeException('A session is already saved. Run status or logout first.');
        }

        fwrite(STDERR, 'Phone number for your own Eitaa account, including +: ');
        $challenge = $client->requestCode(trim((string) fgets(STDIN)));
        printf("Code requested via %s.\n", $challenge->delivery);
        $code = promptSecret('Eitaa verification code: ');

        try {
            $session = $client->verifyCode($challenge, $code);
        } catch (EitaaRpcException $error) {
            if ($error->reason !== 'SESSION_PASSWORD_NEEDED') {
                throw $error;
            }
            $session = $client->verifyPassword($challenge, $code, promptSecret('Eitaa second-factor password: '));
        }
        $store->save($session);
        echo "Eitaa session saved.\n";
    } elseif ($session === null) {
        echo "No Eitaa session is saved.\n";
    } elseif ($operation === 'status') {
        echo $client->checkSession($session) ? "Eitaa session is active.\n" : "Eitaa session is expired or rejected.\n";
    } else {
        $client->logout($session);
        $store->clear();
        echo "Eitaa session removed.\n";
    }
} catch (EitaaRpcException $error) {
    fprintf(STDERR, "Eitaa rejected the request (RPC %d%s).\n", $error->getCode(), $error->reason === null ? '' : ', ' . $error->reason);
    exit(1);
} catch (InvalidArgumentException | RuntimeException | JsonException $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
