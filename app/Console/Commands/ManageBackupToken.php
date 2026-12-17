<?php

namespace App\Console\Commands;

use App\Models\BackupDefinition;
use App\Monitoring\BackupSchedule;
use App\Support\AdminAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ManageBackupToken extends Command
{
    protected $signature = 'monitor:backup-token {backup : Backup registration ID} {--revoke : Disable backup reports}';

    protected $description = 'Issue, replace or revoke the credential for one backup';

    public function handle(): int
    {
        $id = filter_var($this->argument('backup'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->error('Enter a valid backup registration ID.');

            return self::FAILURE;
        }

        $revoke = $this->option('revoke');
        $result = DB::transaction(static function () use ($id, $revoke): ?array {
            $backup = BackupDefinition::query()->whereNull('archived_at')->lockForUpdate()->find($id);
            if ($backup === null) {
                return null;
            }
            if ($revoke && $backup->token_hash === null) {
                return ['token' => null];
            }

            $event = $revoke ? 'revoked' : ($backup->token_hash === null ? 'issued' : 'rotated');
            $token = $revoke ? null : bin2hex(random_bytes(32));
            if ($event === 'issued') {
                BackupSchedule::restart($backup, now()->toImmutable());
            }
            $backup->token_hash = $token === null ? null : hash('sha256', $token);
            $backup->save();
            AdminAccount::audit('backup.token.'.$event, backupId: $backup->id);

            return ['token' => $token];
        });

        if ($result === null) {
            $this->error('Active backup registration not found.');

            return self::FAILURE;
        }
        if ($result['token'] !== null) {
            $this->line($result['token']);
        }

        return self::SUCCESS;
    }
}
