<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Support\AdminAccount;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ManageServerToken extends Command
{
    protected $signature = 'monitor:server-token {server : Server registration ID} {--revoke : Disable report acceptance}';

    protected $description = 'Issue, replace or revoke the credential for one server agent';

    public function handle(): int
    {
        $id = filter_var($this->argument('server'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            $this->error('Enter a valid server registration ID.');

            return self::FAILURE;
        }

        $result = DB::transaction(function () use ($id): ?array {
            $server = Server::query()->whereNull('archived_at')->lockForUpdate()->find($id);
            if ($server === null) {
                return null;
            }

            if ($this->option('revoke') && $server->agent_token_hash === null) {
                return ['token' => null];
            }

            $event = $this->option('revoke') ? 'revoked' : ($server->agent_token_hash === null ? 'issued' : 'rotated');
            $token = $this->option('revoke') ? null : bin2hex(random_bytes(32));
            $server->agent_token_hash = $token === null ? null : hash('sha256', $token);
            $server->save();
            AdminAccount::audit('server.token.'.$event, serverId: $server->id);

            return ['token' => $token];
        });

        if ($result === null) {
            $this->error('Active server registration not found.');

            return self::FAILURE;
        }

        if ($result['token'] !== null) {
            $this->line($result['token']);
        }

        return self::SUCCESS;
    }
}
