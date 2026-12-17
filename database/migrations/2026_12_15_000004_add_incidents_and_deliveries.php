<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incidents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('application_id')->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('active_slot')->nullable();
            $table->unique(['application_id', 'active_slot']);
            $table->string('severity', 16);
            $table->timestamp('opened_at');
            $table->timestamp('last_observed_at');
            $table->timestamp('escalated_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable()->index();
            $table->json('opening_evidence');
            $table->json('latest_evidence');
        });

        Schema::create('discord_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('incident_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->unique(['incident_id', 'kind']);
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at');
            $table->timestamp('sent_at')->nullable();
            $table->string('failure', 40)->nullable();
            $table->timestamp('created_at')->index();
            $table->index(['status', 'available_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discord_deliveries');
        Schema::dropIfExists('incidents');
    }
};
