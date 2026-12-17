<?php

namespace App\Monitoring;

/** The one health vocabulary for applications, servers and backups. */
enum Health: string
{
    case Healthy = 'healthy';
    case Warning = 'warning';
    case Critical = 'critical';
    case Unknown = 'unknown';

    /** Lower is more urgent. It orders what needs attention. */
    public function urgency(): int
    {
        return match ($this) {
            self::Critical => 0,
            self::Warning => 1,
            self::Unknown => 2,
            self::Healthy => 3,
        };
    }
}
