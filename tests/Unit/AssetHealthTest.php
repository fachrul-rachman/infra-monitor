<?php

use App\Monitoring\AssetHealth;
use App\Monitoring\Health;

it('maps every backup status to the approved health value', function (string $status, Health $health): void {
    expect(AssetHealth::backup($status))->toBe($health);
})->with([
    'succeeded' => ['Succeeded', Health::Healthy],
    'failed' => ['Failed', Health::Critical],
    'missed report' => ['Missed report', Health::Warning],
    'overdue' => ['Overdue', Health::Warning],
    'running' => ['Running', Health::Unknown],
    'awaiting scheduled report' => ['Awaiting scheduled report', Health::Unknown],
    'awaiting first scheduled run' => ['Awaiting first scheduled run', Health::Unknown],
    'reporting not configured' => ['Reporting not configured', Health::Unknown],
    'archived' => ['Archived', Health::Unknown],
]);

it('orders health from the most to the least urgent', function (): void {
    $ordered = collect(Health::cases())->sortBy(fn (Health $health): int => $health->urgency())->map->value->values()->all();

    expect($ordered)->toBe(['critical', 'warning', 'unknown', 'healthy']);
});
