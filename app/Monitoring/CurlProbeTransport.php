<?php

namespace App\Monitoring;

use Carbon\CarbonImmutable;
use CurlHandle;
use SensitiveParameter;

class CurlProbeTransport
{
    /** @param list<string> $addresses */
    public function request(
        string $url,
        string $host,
        int $port,
        array $addresses,
        int $timeoutMs,
        int $expectedStatus,
        int $dnsLatencyMs = 0,
        #[SensitiveParameter] ?string $bearerToken = null,
    ): ProbeResult {
        if ($url === '' || ($bearerToken !== null && (
            ! str_starts_with($url, 'https://') || strlen($bearerToken) > BearerToken::MAX_LENGTH
            || preg_match(BearerToken::PATTERN, $bearerToken) !== 1
        ))) {
            return new ProbeResult(CheckOutcome::Blocked);
        }

        $curl = curl_init();
        if ($curl === false) {
            return new ProbeResult(CheckOutcome::ProbeUnavailable);
        }

        $pinned = array_map(static fn (string $ip): string => str_contains($ip, ':') ? '['.$ip.']' : $ip, $addresses);
        $headerBytes = 0;
        $bodyBytes = 0;
        $bodyLimitReached = false;
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_PROTOCOLS_STR => $bearerToken === null ? 'http,https' : 'https',
            CURLOPT_RESOLVE => [$host.':'.$port.':'.implode(',', $pinned)],
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CERTINFO => true,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_USERAGENT => 'InfraMonitor/1.0',
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use (&$headerBytes): int {
                $bytes = strlen($line);
                $headerBytes += $bytes;

                return $headerBytes > 32_768 ? 0 : $bytes;
            },
            CURLOPT_WRITEFUNCTION => static function (CurlHandle $handle, string $chunk) use (&$bodyBytes, &$bodyLimitReached): int {
                $bytes = strlen($chunk);
                $bodyBytes += $bytes;
                if ($bodyBytes >= 65_536) {
                    // The MVP checks the response headers and discards the body.
                    $bodyLimitReached = true;

                    return 0;
                }

                return $bytes;
            },
        ];

        if ($bearerToken !== null) {
            $options[CURLOPT_HTTPHEADER] = ['Authorization: Bearer '.$bearerToken];
        }

        if (! curl_setopt_array($curl, $options)) {
            return new ProbeResult(CheckOutcome::ProbeUnavailable);
        }

        curl_exec($curl);
        $error = curl_errno($curl);
        $primary = curl_getinfo($curl, CURLINFO_PRIMARY_IP);
        if ($primary !== ''
            && ! in_array(inet_pton($primary), array_map('inet_pton', $addresses), true)) {
            return new ProbeResult(CheckOutcome::Blocked);
        }

        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($error !== CURLE_OK && ! ($error === CURLE_WRITE_ERROR && $bodyLimitReached && $status >= 200)) {
            return new ProbeResult(match ($error) {
                CURLE_OPERATION_TIMEDOUT => CheckOutcome::Timeout,
                CURLE_COULDNT_RESOLVE_HOST => CheckOutcome::DnsFailure,
                CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CACERT, CURLE_SSL_CERTPROBLEM,
                CURLE_SSL_CACERT_BADFILE, CURLE_SSL_CIPHER => CheckOutcome::TlsFailure,
                CURLE_COULDNT_CONNECT, CURLE_GOT_NOTHING, CURLE_RECV_ERROR, CURLE_SEND_ERROR => CheckOutcome::ConnectionFailure,
                default => CheckOutcome::ProbeUnavailable,
            });
        }

        if ($status < 200 || $status > 599) {
            return new ProbeResult(CheckOutcome::ConnectionFailure);
        }

        $latencyMs = $dnsLatencyMs + (int) round((int) curl_getinfo($curl, CURLINFO_STARTTRANSFER_TIME_T) / 1000);
        $outcome = match (true) {
            $status !== $expectedStatus => CheckOutcome::UnexpectedStatus,
            $latencyMs >= config()->integer('monitoring.slow_ms') => CheckOutcome::Slow,
            default => CheckOutcome::Ok,
        };

        return new ProbeResult($outcome, $status, $latencyMs, $this->tlsExpiration($curl));
    }

    private function tlsExpiration(CurlHandle $curl): ?CarbonImmutable
    {
        $leaf = curl_getinfo($curl, CURLINFO_CERTINFO)[0] ?? [];
        $pem = $leaf['Cert'] ?? null;
        $certificate = $pem === null ? false : @openssl_x509_parse($pem);
        $expires = $certificate['validTo_time_t'] ?? null;
        if (! is_int($expires) && isset($leaf['Expire date'])) {
            $expires = strtotime($leaf['Expire date']);
        }

        return is_int($expires) ? CarbonImmutable::createFromTimestampUTC($expires) : null;
    }
}
