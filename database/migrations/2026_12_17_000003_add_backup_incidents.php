<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backup_runs', function (Blueprint $table): void {
            $table->unsignedBigInteger('size_bytes')->nullable();
        });
        Schema::table('incidents', function (Blueprint $table): void {
            $table->foreignId('backup_definition_id')->nullable()->index()->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('incidents', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('backup_definition_id');
        });
        Schema::table('backup_runs', function (Blueprint $table): void {
            $table->dropColumn('size_bytes');
        });
    }
};
