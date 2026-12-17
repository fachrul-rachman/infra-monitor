<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servers', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120)->unique();
            $table->string('environment', 40);
            $table->char('agent_token_hash', 64)->nullable()->unique();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('server_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->constrained();
            $table->uuid('report_id');
            $table->string('agent_version', 24);
            $table->timestamp('observed_at');
            $table->timestamp('received_at');
            $table->unsignedSmallInteger('cpu')->nullable();
            $table->unsignedSmallInteger('memory')->nullable();
            $table->unsignedSmallInteger('disk')->nullable();
            $table->json('permission_denied');
            $table->unique(['server_id', 'report_id']);
            $table->index(['server_id', 'observed_at', 'id']);
            $table->index('received_at');
        });

        Schema::create('server_heartbeat_incidents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->constrained();
            $table->unsignedSmallInteger('active_slot')->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('resolved_at')->nullable();
            $table->unique(['server_id', 'active_slot']);
            $table->index('resolved_at');
        });

        Schema::table('audit_events', function (Blueprint $table): void {
            $table->foreignId('server_id')->nullable()->index()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('audit_events', function (Blueprint $table): void {
            $table->dropIndex(['server_id']);
            $table->dropConstrainedForeignId('server_id');
        });
        Schema::dropIfExists('server_heartbeat_incidents');
        Schema::dropIfExists('server_reports');
        Schema::dropIfExists('servers');
    }
};
