<?php

use App\Monitoring\MonitoredUrl;

it('accepts a public web address on the standard port', function (string $url, string $host, int $port): void {
    expect(MonitoredUrl::parse($url))->toBe(['host' => $host, 'port' => $port]);
})->with([
    'https with a path' => ['https://support.example.com/app', 'support.example.com', 443],
    'http' => ['http://example.org', 'example.org', 80],
    'query string' => ['https://Example.com/health?probe=1', 'example.com', 443],
    'explicit standard port' => ['https://example.com:443/', 'example.com', 443],
]);

it('rejects an address that is not a plain public web address', function (string $url): void {
    expect(MonitoredUrl::parse($url))->toBeNull();
})->with([
    'ip literal' => ['http://127.0.0.1/'],
    'ipv6 literal' => ['http://[::1]/'],
    'single label host' => ['https://localhost/'],
    'nonstandard port' => ['https://example.com:8443/'],
    'username and password' => ['https://user:secret@example.com/'],
    'fragment' => ['https://example.com/#top'],
    'other scheme' => ['ftp://example.com/'],
    'script scheme' => ['javascript:alert(1)'],
    'no scheme' => ['example.com/path'],
    'space in address' => ['https://exa mple.com/'],
    'backslash' => ['https://example.com\\@evil.test/'],
    'empty' => [''],
]);
