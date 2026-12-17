<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table): void {
            $table->boolean('external_check_enabled')->default(true);
            $table->unsignedSmallInteger('expected_http_status')->default(200);
            $table->unsignedInteger('external_check_generation')->default(1);
        });

        Schema::create('external_observations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('application_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('generation');
            $table->timestamp('scheduled_at');
            $table->timestamp('checked_at')->index();
            $table->string('outcome', 32);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->timestamp('tls_expires_at')->nullable();
            $table->unsignedSmallInteger('streak');
            $table->string('confirmed_status', 16);
            $table->unique(['application_id', 'generation', 'scheduled_at'], 'external_observation_slot');
            $table->index(['application_id', 'scheduled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('external_observations');

        Schema::table('applications', function (Blueprint $table): void {
            $table->dropColumn(['external_check_enabled', 'expected_http_status', 'external_check_generation']);
        });
    }
};
