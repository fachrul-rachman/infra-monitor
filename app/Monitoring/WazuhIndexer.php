<?php

namespace App\Monitoring;

use CurlHandle;

class WazuhIndexer
{
    public function origin(): ?string
    {
        $origin = rtrim(config()->string('wazuh.origin'), '/');
        if (preg_match('/\Ahttps:\/\/([a-z0-9.-]+)(?::(?:443|9200))?\z/i', $origin, $parts) !== 1
            || filter_var($parts[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            return null;
        }

        return strtolower($origin);
    }

    public function sourceKey(): ?string
    {
        $origin = $this->origin();

        return $origin === null ? null : hash('sha256', $origin);
    }

    /** @param array<string, mixed> $query
     * @return array<string, mixed>|null
     */
    public function search(array $query): ?array
    {
        $origin = $this->origin();
        $username = config()->string('wazuh.username');
        $password = config()->string('wazuh.password');
        $ca = config()->string('wazuh.ca_bundle');
        if ($origin === null || $username === '' || $password === '' || ($ca !== '' && ! is_readable($ca))) {
            return null;
        }

        $curl = curl_init($origin.'/wazuh-findings-v5-*/_search?allow_no_indices=false&ignore_unavailable=false');
        if ($curl === false) {
            return null;
        }

        $body = '';
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($query, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERNAME => $username,
            CURLOPT_PASSWORD => $password,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => 2000,
            CURLOPT_TIMEOUT_MS => 5000,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $chunk) use (&$body): int {
                $length = strlen($chunk);
                if (strlen($body) + $length > 524_288) {
                    return 0;
                }
                $body .= $chunk;

                return $length;
            },
        ];
        if ($ca !== '') {
            $options[CURLOPT_CAINFO] = $ca;
        }
        if (! curl_setopt_array($curl, $options) || curl_exec($curl) === false || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200) {
            return null;
        }

        $decoded = json_decode($body, true, 32);

        return is_array($decoded) ? $decoded : null;
    }
}
