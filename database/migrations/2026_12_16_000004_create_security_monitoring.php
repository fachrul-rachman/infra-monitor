<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->char('wazuh_source_key', 64)->nullable();
            $table->string('wazuh_agent_id', 24)->nullable();
            $table->timestamp('wazuh_mapped_at')->nullable();
            $table->unique(['wazuh_source_key', 'wazuh_agent_id']);
        });

        Schema::create('security_findings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->index()->constrained();
            $table->char('source_key', 64);
            $table->string('agent_id', 24);
            $table->string('event_id', 128);
            $table->string('rule_id', 128);
            $table->string('severity', 16);
            $table->timestamp('observed_at')->index();
            $table->timestamp('received_at');
            $table->timestamp('closed_at')->nullable()->index();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('closure_reason', 500)->nullable();
            $table->unique(['source_key', 'event_id', 'rule_id']);
        });

        Schema::create('wazuh_checkpoints', function (Blueprint $table): void {
            $table->id();
            $table->char('source_key', 64)->unique();
            $table->timestamp('completed_through')->nullable();
            $table->timestamp('window_end')->nullable();
            $table->json('cursor')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wazuh_checkpoints');
        Schema::dropIfExists('security_findings');
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropUnique(['wazuh_source_key', 'wazuh_agent_id']);
            $table->dropColumn(['wazuh_source_key', 'wazuh_agent_id', 'wazuh_mapped_at']);
        });
    }
};
