<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;

final class AdminAccount
{
    public const SLOT = 1;

    public static function normalizePhone(string $phone): ?string
    {
        $phone = str_replace([' ', '-', '(', ')'], '', trim($phone));
        $phone = str_starts_with($phone, '0') ? '+62'.substr($phone, 1) : $phone;

        return preg_match('/^\+[1-9][0-9]{7,14}$/D', $phone) === 1 ? $phone : null;
    }

    public static function audit(string $event, ?User $user = null, ?int $applicationId = null, ?int $serverId = null, ?int $backupId = null): void
    {
        DB::table('audit_events')->insert([
            'event' => $event,
            'user_id' => $user?->id,
            ...($applicationId === null ? [] : ['application_id' => $applicationId]),
            ...($serverId === null ? [] : ['server_id' => $serverId]),
            ...($backupId === null ? [] : ['backup_definition_id' => $backupId]),
            'created_at' => now(),
        ]);
    }
}
