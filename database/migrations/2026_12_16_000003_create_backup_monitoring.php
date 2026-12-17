<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_definitions', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('environment', 40);
            $table->char('daily_time', 5);
            $table->string('timezone', 64);
            $table->timestamp('schedule_since');
            $table->timestamp('next_evaluation_at')->index();
            $table->char('token_hash', 64)->nullable()->unique();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('backup_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('backup_definition_id')->constrained();
            $table->uuid('run_id')->nullable();
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('first_received_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('finished_received_at')->nullable();
            $table->timestamp('missed_at')->nullable();
            $table->string('outcome', 12)->nullable();
            $table->timestamps();
            $table->unique(['backup_definition_id', 'run_id']);
            $table->unique(['backup_definition_id', 'scheduled_for']);
            $table->index(['backup_definition_id', 'finished_at']);
            $table->index('updated_at');
        });

        Schema::create('backup_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('backup_definition_id')->constrained();
            $table->foreignId('backup_run_id')->constrained()->cascadeOnDelete();
            $table->uuid('event_id');
            $table->string('event_type', 12);
            $table->timestamp('observed_at');
            $table->timestamp('received_at');
            $table->unique(['backup_definition_id', 'event_id']);
            $table->unique(['backup_run_id', 'event_type']);
        });

        Schema::table('audit_events', function (Blueprint $table): void {
            $table->foreignId('backup_definition_id')->nullable()->index()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('audit_events', function (Blueprint $table): void {
            $table->dropIndex(['backup_definition_id']);
            $table->dropConstrainedForeignId('backup_definition_id');
        });
        Schema::dropIfExists('backup_events');
        Schema::dropIfExists('backup_runs');
        Schema::dropIfExists('backup_definitions');
    }
};
