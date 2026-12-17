<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\AdminAccount;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

final class ManageAdmin extends Command
{
    protected $signature = 'admin:access {action : create or recover}';

    protected $description = 'Provision or recover the single administrator using interactive input';

    public function handle(): int
    {
        $action = $this->argument('action');
        if (! in_array($action, ['create', 'recover'], true)) {
            $this->error('Choose create or recover.');

            return self::INVALID;
        }

        if (! $this->input->isInteractive()) {
            $this->error('This command requires an interactive terminal.');

            return self::INVALID;
        }

        if ($action === 'recover' && ! $this->confirm('Reset the password, two-factor enrollment and existing access?')) {
            return self::FAILURE;
        }

        $phone = $action === 'create' ? AdminAccount::normalizePhone((string) $this->ask('Admin phone number')) : null;
        if ($action === 'create' && $phone === null) {
            $this->error('Enter a valid international phone number, such as +62 followed by the number.');

            return self::INVALID;
        }

        $password = $this->secret('New password', false);
        $confirmation = $this->secret('Confirm password', false);
        $validator = Validator::make(
            ['password' => $password, 'password_confirmation' => $confirmation],
            ['password' => ['required', 'confirmed', 'max:72', Password::min(12)]],
        );
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::INVALID;
        }

        if (! is_string($password) || strlen($password) > 72) {
            $this->error('Use a password of at most 72 bytes.');

            return self::INVALID;
        }

        try {
            $saved = DB::transaction(function () use ($action, $phone, $password): bool {
                $user = User::query()->where('admin_slot', AdminAccount::SLOT)->lockForUpdate()->first();

                if ($action === 'create') {
                    if ($user !== null) {
                        return false;
                    }

                    $user = new User;
                    $user->forceFill([
                        'name' => 'Admin',
                        'email' => 'admin@infra-monitor.invalid',
                        'phone' => $phone,
                        'admin_slot' => AdminAccount::SLOT,
                    ]);
                } elseif ($user === null) {
                    return false;
                }

                $user->forceFill([
                    'password' => $password,
                    'auth_version' => ((int) $user->auth_version) + 1,
                    'remember_token' => null,
                    'totp_secret' => null,
                    'totp_step' => null,
                    'recovery_hashes' => null,
                ])->save();

                AdminAccount::audit($action === 'create' ? 'admin.created' : 'admin.recovered', $user);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            $saved = false;
        }

        if (! $saved) {
            $this->error('The requested action is unavailable for the current Admin account.');

            return self::FAILURE;
        }

        $this->info('Admin access saved. Sign in to enroll an authenticator.');

        return self::SUCCESS;
    }
}
