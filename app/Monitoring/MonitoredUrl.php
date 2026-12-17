<?php

namespace App\Monitoring;

/**
 * The one rule for what counts as an acceptable address to monitor. Registration
 * and the probe both use it, so they cannot disagree. It only checks the shape.
 * The probe still resolves the host and refuses any nonpublic address (RD3).
 */
final class MonitoredUrl
{
    /** @return array{host: string, port: int}|null Null when the address is not acceptable. */
    public static function parse(string $url): ?array
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }

        $scheme = $parts['scheme'] ?? null;
        $host = isset($parts['host']) ? strtolower($parts['host']) : '';
        $standardPort = $scheme === 'https' ? 443 : 80;
        $port = $parts['port'] ?? $standardPort;

        // The last label must start with a letter, which also rejects IP literals.
        if (! in_array($scheme, ['https', 'http'], true)
            || $port !== $standardPort
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url) === 1
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || preg_match('/\.[a-z][a-z0-9-]*$/D', $host) !== 1) {
            return null;
        }

        return ['host' => $host, 'port' => $port];
    }
}
