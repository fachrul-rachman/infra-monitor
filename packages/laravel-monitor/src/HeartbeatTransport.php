<?php

namespace InfraMonitor\LaravelMonitor;

use CurlHandle;

final class HeartbeatTransport
{
    public function send(string $url, string $token, string $body): bool
    {
        $curl = curl_init($url);
        if ($curl === false) {
            return false;
        }

        $received = 0;
        if (! curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'Authorization: Bearer '.$token,
            ],
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => 1500,
            CURLOPT_TIMEOUT_MS => 3000,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $chunk) use (&$received): int {
                $bytes = strlen($chunk);
                $received += $bytes;

                return $received > 4096 ? 0 : $bytes;
            },
        ])) {
            return false;
        }

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $received = 0;
            $completed = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($completed !== false && in_array($status, [200, 201], true)) {
                return true;
            }

            $transient = $status >= 500 || in_array(curl_errno($curl), [
                CURLE_OPERATION_TIMEDOUT,
                CURLE_COULDNT_RESOLVE_HOST,
                CURLE_COULDNT_CONNECT,
                CURLE_SEND_ERROR,
                CURLE_RECV_ERROR,
                CURLE_GOT_NOTHING,
            ], true);
            if (! $transient) {
                break;
            }

            if ($attempt === 0) {
                usleep(random_int(200_000, 400_000));
            }
        }

        return false;
    }
}
