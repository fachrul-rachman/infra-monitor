<?php

namespace App\Monitoring;

enum CheckOutcome: string
{
    case Ok = 'ok';
    case Slow = 'slow';
    case UnexpectedStatus = 'unexpected_status';
    case DnsFailure = 'dns_failure';
    case ConnectionFailure = 'connection_failure';
    case TlsFailure = 'tls_failure';
    case Timeout = 'timeout';
    case Blocked = 'blocked';
    case ProbeUnavailable = 'probe_unavailable';

    public function candidateStatus(): string
    {
        return match ($this) {
            self::Ok => 'healthy',
            self::Blocked, self::ProbeUnavailable => 'unknown',
            default => 'warning',
        };
    }
}
