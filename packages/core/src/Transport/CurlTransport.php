<?php

declare(strict_types=1);

namespace Ostaddehdari\EitaaClient\Transport;

use CurlHandle;
use Ostaddehdari\EitaaClient\Protocol\SendCodeCodec;

final class CurlTransport implements BinaryTransport
{
    private const ENDPOINT = 'https://bagher.eitaa.ir/eitaa/';

    public function post(string $body): string
    {
        $handle = curl_init(self::ENDPOINT);
        if ($handle === false) {
            throw new TransportException('Could not initialize cURL.');
        }

        $response = '';
        $tooLarge = false;
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type:', 'Accept: */*'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $chunk) use (&$response, &$tooLarge): int {
                $size = strlen($chunk);
                if ($size > SendCodeCodec::MAX_RESPONSE_BYTES - strlen($response)) {
                    $tooLarge = true;
                    return 0;
                }

                $response .= $chunk;
                return $size;
            },
        ];

        if (!curl_setopt_array($handle, $options)) {
            throw new TransportException('Could not configure cURL.');
        }

        if (curl_exec($handle) === false) {
            if ($tooLarge) {
                throw new TransportException('Eitaa response exceeds the size limit.');
            }

            $errno = curl_errno($handle);
            $message = $errno === CURLE_OPERATION_TIMEDOUT ? 'Eitaa connection timed out.' : 'Eitaa network request failed.';

            throw new TransportException($message, $errno);
        }

        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        if ($status < 200 || $status >= 300) {
            throw new TransportException('Eitaa returned HTTP ' . $status . '.', $status);
        }

        return $response;
    }
}
