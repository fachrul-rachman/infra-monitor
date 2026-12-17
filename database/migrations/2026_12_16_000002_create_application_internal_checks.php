<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_internal_checks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('application_id')->constrained();
            $table->uuid('report_id');
            $table->string('package_version', 24);
            $table->timestamp('observed_at');
            $table->timestamp('received_at')->index();
            $table->string('database_status', 12);
            $table->string('storage_status', 12);
            $table->unique(['application_id', 'report_id']);
            $table->index(['application_id', 'observed_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_internal_checks');
    }
};
