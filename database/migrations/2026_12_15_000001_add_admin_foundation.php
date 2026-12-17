<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedTinyInteger('admin_slot')->nullable()->unique();
            $table->string('phone', 16)->nullable()->unique();
            $table->unsignedBigInteger('auth_version')->default(0);
            $table->text('totp_secret')->nullable();
            $table->unsignedBigInteger('totp_step')->nullable();
            $table->text('recovery_hashes')->nullable();
        });

        Schema::create('audit_events', function (Blueprint $table) {
            $table->id();
            $table->string('event', 64);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['admin_slot']);
            $table->dropUnique(['phone']);
            $table->dropColumn(['admin_slot', 'phone', 'auth_version', 'totp_secret', 'totp_step', 'recovery_hashes']);
        });
    }
};
