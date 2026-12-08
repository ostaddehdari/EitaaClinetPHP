<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaClient;

use InvalidArgumentException;
use Ostaddehdari\EitaaClient\Protocol\SendCodeCodec;
use Ostaddehdari\EitaaClient\Transport\BinaryTransport;
use Ostaddehdari\EitaaClient\Transport\CurlTransport;

final class EitaaClient
{
    private readonly SendCodeCodec $codec;

    public function __construct(
        private readonly int $apiId,
        private readonly string $apiHash,
        private readonly BinaryTransport $transport = new CurlTransport(),
    ) {
        if ($apiId <= 0 || $apiId > 0x7fffffff || preg_match('/\A[a-f0-9]{32}\z/iD', $apiHash) !== 1) {
            throw new InvalidArgumentException('A valid Eitaa API ID and hash are required.');
        }

        $this->codec = new SendCodeCodec();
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
