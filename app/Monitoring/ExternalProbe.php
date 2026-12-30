<?php

namespace App\Monitoring;

use SensitiveParameter;

class ExternalProbe
{
    public function __construct(
        private readonly DnsResolver $dns,
        private readonly CurlProbeTransport $transport,
    ) {}

    public function run(string $url, int $expectedStatus, #[SensitiveParameter] ?string $bearerToken = null): ProbeResult
    {
        $target = MonitoredUrl::parse($url);
        if ($target === null || ($bearerToken !== null && $target['port'] !== 443)) {
            return new ProbeResult(CheckOutcome::Blocked);
        }
        ['host' => $host, 'port' => $port] = $target;

        $budget = config()->integer('monitoring.timeout_seconds');
        $start = hrtime(true);
        $addresses = $this->dns->resolve($host, (float) $budget);
        if ($addresses === null) {
            return new ProbeResult(CheckOutcome::Timeout);
        }
        if ($addresses === []) {
            return new ProbeResult(CheckOutcome::DnsFailure);
        }
        if (count($addresses) > 64 || ! array_all($addresses, self::isPublic(...))) {
            return new ProbeResult(CheckOutcome::Blocked);
        }

        $dnsLatencyMs = (int) ceil((hrtime(true) - $start) / 1_000_000);
        $remaining = $budget * 1000 - $dnsLatencyMs;
        if ($remaining <= 0) {
            return new ProbeResult(CheckOutcome::Timeout);
        }

        return $this->transport->request($url, $host, $port, $addresses, $remaining, $expectedStatus, $dnsLatencyMs, $bearerToken);
    }

    private static function isPublic(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }

        $bytes = inet_pton($address);
        if ($bytes === false) {
            return false;
        }

        if (strlen($bytes) === 4) {
            $first = ord($bytes[0]);
            $second = ord($bytes[1]);

            return $first < 224 && ! ($first === 100 && $second >= 64 && $second <= 127);
        }

        // Require globally allocated IPv6 unicast. Reject transition ranges with embedded IPv4.
        return (ord($bytes[0]) & 0xE0) === 0x20
            && ! str_starts_with($bytes, "\x20\x02")
            && ! str_starts_with($bytes, "\x20\x01\x00\x00");
    }
}
