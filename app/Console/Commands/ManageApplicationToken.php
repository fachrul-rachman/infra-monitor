<?php

namespace App\Console\Commands;

use App\Models\Application;
use App\Support\AdminAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ManageApplicationToken extends Command
{
    protected $signature = 'monitor:application-token {application : Application registration ID} {--revoke : Disable Laravel reports}';

    protected $description = 'Issue, replace or revoke the credential for one Laravel application';

    public function handle(): int
    {
        $id = filter_var($this->argument('application'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->error('Enter a valid application registration ID.');

            return self::FAILURE;
        }

        $revoke = $this->option('revoke');
        $result = DB::transaction(static function () use ($id, $revoke): ?array {
            $application = Application::query()->whereNull('archived_at')->lockForUpdate()->find($id);
            if ($application === null) {
                return null;
            }
            if ($revoke && $application->laravel_token_hash === null) {
                return ['token' => null];
            }

            $event = $revoke ? 'revoked' : ($application->laravel_token_hash === null ? 'issued' : 'rotated');
            $token = $revoke ? null : bin2hex(random_bytes(32));
            $application->laravel_token_hash = $token === null ? null : hash('sha256', $token);
            $application->save();
            AdminAccount::audit('application.token.'.$event, applicationId: $application->id);

            return ['token' => $token];
        });

        if ($result === null) {
            $this->error('Active application registration not found.');

            return self::FAILURE;
        }
        if ($result['token'] !== null) {
            $this->line($result['token']);
        }

        return self::SUCCESS;
    }
}
