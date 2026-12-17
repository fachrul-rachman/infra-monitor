<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applications', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('environment', 40);
            $table->string('url', 2048);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::table('audit_events', function (Blueprint $table): void {
            $table->foreignId('application_id')->nullable()->index()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('audit_events', function (Blueprint $table): void {
            $table->dropIndex(['application_id']);
            $table->dropConstrainedForeignId('application_id');
        });

        Schema::dropIfExists('applications');
    }
};
