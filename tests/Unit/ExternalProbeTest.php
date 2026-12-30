<?php

use App\Monitoring\CheckOutcome;
use App\Monitoring\CurlProbeTransport;
use App\Monitoring\DnsResolver;
use App\Monitoring\ExternalProbe;
use App\Monitoring\ProbeResult;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class);

it('does not resolve or connect when the address shape is unsafe', function (): void {
    $dns = Mockery::mock(DnsResolver::class);
    $transport = Mockery::mock(CurlProbeTransport::class);
    $dns->shouldNotReceive('resolve');
    $transport->shouldNotReceive('request');

    $probe = new ExternalProbe($dns, $transport);
    foreach (['https://approved.example:8443/health', 'http://127.0.0.1/health', 'https://localhost/', 'https://user:pass@approved.example/', 'ftp://approved.example/'] as $target) {
        expect($probe->run($target, 200)->outcome)->toBe(CheckOutcome::Blocked);
    }
    expect($probe->run('http://approved.example/health', 200, 'test-token')->outcome)->toBe(CheckOutcome::Blocked);
});

it('passes a bearer token to the transport after validating an HTTPS destination', function (): void {
    $url = 'https://approved.example/health';
    $token = 'test-bearer.probe';
    $addresses = ['8.8.8.8'];
    $dns = Mockery::mock(DnsResolver::class);
    $dns->shouldReceive('resolve')->once()->with('approved.example', 10.0)->andReturn($addresses);
    $transport = Mockery::mock(CurlProbeTransport::class);
    $transport->shouldReceive('request')->once()->with(
        $url, 'approved.example', 443, $addresses, Mockery::type('int'), 200, Mockery::type('int'), $token,
    )->andReturn(new ProbeResult(CheckOutcome::Ok, 200, 50));

    expect((new ExternalProbe($dns, $transport))->run($url, 200, $token)->outcome)->toBe(CheckOutcome::Ok);
});

it('blocks bearer credentials on plain HTTP and invalid credentials before connecting', function (): void {
    $transport = new CurlProbeTransport;

    expect($transport->request('http://fixture.example/health', 'fixture.example', 80, ['127.0.0.1'], 10, 200, 0, 'test-token')->outcome)
        ->toBe(CheckOutcome::Blocked)
        ->and($transport->request('https://fixture.example/health', 'fixture.example', 443, ['127.0.0.1'], 10, 200, 0, "test-token\r\n")->outcome)
        ->toBe(CheckOutcome::Blocked);
});

it('rejects the whole DNS answer when an address is nonpublic', function (string $nonpublic): void {
    $dns = Mockery::mock(DnsResolver::class);
    $dns->shouldReceive('resolve')->once()->with('approved.example', 10.0)->andReturn(['8.8.8.8', $nonpublic]);
    $transport = Mockery::mock(CurlProbeTransport::class);
    $transport->shouldNotReceive('request');

    expect((new ExternalProbe($dns, $transport))->run('https://approved.example/health', 200)->outcome)
        ->toBe(CheckOutcome::Blocked);
})->with(['127.0.0.1', '192.168.1.20', '169.254.10.1', '100.64.3.1', '224.0.0.1', '::1', 'fd00::1', '::ffff:127.0.0.1']);

it('passes only the validated addresses and remaining budget to the HTTP transport', function (): void {
    $addresses = ['8.8.8.8', '2606:4700:4700::1111'];
    $dns = Mockery::mock(DnsResolver::class);
    $dns->shouldReceive('resolve')->once()->with('approved.example', 10.0)->andReturn($addresses);
    $transport = Mockery::mock(CurlProbeTransport::class);
    $transport->shouldReceive('request')->once()->with(
        'https://approved.example/health', 'approved.example', 443, $addresses,
        Mockery::on(static fn (int $remaining): bool => $remaining > 0 && $remaining <= 10_000), 200,
        Mockery::on(static fn (int $dnsLatencyMs): bool => $dnsLatencyMs >= 0 && $dnsLatencyMs < 10_000),
        null,
    )->andReturn(new ProbeResult(CheckOutcome::Ok, 200, 50));

    expect((new ExternalProbe($dns, $transport))->run('https://approved.example/health', 200)->outcome)
        ->toBe(CheckOutcome::Ok);
});

it('reports DNS failure and timeout before attempting HTTP', function (?array $addresses, CheckOutcome $outcome): void {
    $dns = Mockery::mock(DnsResolver::class);
    $dns->shouldReceive('resolve')->once()->andReturn($addresses);
    $transport = Mockery::mock(CurlProbeTransport::class);
    $transport->shouldNotReceive('request');

    expect((new ExternalProbe($dns, $transport))->run('https://approved.example/health', 200)->outcome)->toBe($outcome);
})->with([
    'lookup failed' => [[], CheckOutcome::DnsFailure],
    'lookup exhausted time budget' => [null, CheckOutcome::Timeout],
]);

it('checks a controlled HTTP endpoint without following its redirects', function (): void {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) {
        throw new RuntimeException('Could not allocate the HTTP fixture port.');
    }
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr(strrchr((string) $address, ':'), 1);
    $server = new Process([PHP_BINARY, '-S', "127.0.0.1:{$port}", base_path('tests/Fixtures/http-probe.php')]);
    $server->disableOutput();
    $server->start();

    try {
        $ready = false;
        $deadline = microtime(true) + 8;
        do {
            $connection = @stream_socket_client("tcp://127.0.0.1:{$port}", timeout: 0.1);
            if (is_resource($connection)) {
                fclose($connection);
                $ready = true;
                break;
            }
            usleep(20_000);
        } while ($server->isRunning() && microtime(true) < $deadline);

        expect($ready)->toBeTrue();

        // The boundary tests above block loopback in the live probe. Exercise only its transport here.
        $transport = new CurlProbeTransport;
        $request = static fn (string $path, int $timeout = 2000, string $scheme = 'http'): ProbeResult => $transport->request(
            "{$scheme}://fixture.example:{$port}{$path}",
            'fixture.example',
            $port,
            ['127.0.0.1'],
            $timeout,
            200,
        );

        expect($request('/healthy')->outcome)->toBe(CheckOutcome::Ok)
            ->and($request('/large')->outcome)->toBe(CheckOutcome::Ok);
        $redirect = $request('/redirect');
        expect($redirect->outcome)->toBe(CheckOutcome::UnexpectedStatus)->and($redirect->httpStatus)->toBe(302)
            ->and($request('/unavailable')->httpStatus)->toBe(503)
            ->and($request('/healthy', 1000, 'https')->outcome)->toBe(CheckOutcome::TlsFailure);

        config(['monitoring.slow_ms' => 80]);
        expect($request('/slow')->outcome)->toBe(CheckOutcome::Slow)
            ->and($request('/slow', 60)->outcome)->toBe(CheckOutcome::Timeout);
    } finally {
        $server->stop(1);
    }
});
