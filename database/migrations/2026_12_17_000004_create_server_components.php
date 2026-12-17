<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_components', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->constrained();
            $table->string('unit', 100);
            $table->string('label', 80)->nullable();
            $table->foreignId('application_id')->nullable()->index()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['server_id', 'unit']);
        });

        Schema::create('server_component_samples', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_component_id')->constrained()->cascadeOnDelete();
            $table->timestamp('observed_at')->index();
            $table->unsignedBigInteger('cpu_usec')->nullable();
            $table->unsignedBigInteger('memory_bytes')->nullable();
            // Hundredths of a percent of one CPU core, so 100.00% is 10000 and two busy cores is 20000.
            $table->unsignedInteger('cpu')->nullable();
            $table->unique(['server_component_id', 'observed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_component_samples');
        Schema::dropIfExists('server_components');
    }
};
