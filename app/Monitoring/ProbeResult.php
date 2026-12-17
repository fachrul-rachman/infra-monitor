<?php

namespace App\Monitoring;

use Carbon\CarbonImmutable;

final readonly class ProbeResult
{
    public function __construct(
        public CheckOutcome $outcome,
        public ?int $httpStatus = null,
        public ?int $latencyMs = null,
        public ?CarbonImmutable $tlsExpiresAt = null,
    ) {}
}
