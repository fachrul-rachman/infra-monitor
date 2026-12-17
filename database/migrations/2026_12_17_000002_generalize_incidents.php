<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const HEARTBEAT_EVIDENCE = '{"source":"server_heartbeat","freshness_minutes":3}';

    public function up(): void
    {
        Schema::table('incidents', function (Blueprint $table): void {
            $table->string('kind', 32)->default('external_http');
            $table->string('fingerprint', 120)->nullable();
            $table->foreignId('server_id')->nullable()->index()->constrained()->restrictOnDelete();
            $table->dropUnique(['application_id', 'active_slot']);
        });
        Schema::table('incidents', function (Blueprint $table): void {
            $table->unsignedBigInteger('application_id')->nullable()->change();
        });

        DB::table('incidents')->update(['fingerprint' => DB::raw("'external_http:application:' || application_id")]);

        // Server heartbeat incidents join the one incident store.
        foreach (DB::table('server_heartbeat_incidents')->orderBy('id')->cursor() as $row) {
            DB::table('incidents')->insert([
                'server_id' => $row->server_id,
                'kind' => 'server_heartbeat',
                'fingerprint' => 'server_heartbeat:server:'.$row->server_id,
                'severity' => 'warning',
                'active_slot' => $row->active_slot,
                'opened_at' => $row->opened_at,
                'last_observed_at' => $row->resolved_at ?? $row->opened_at,
                'resolved_at' => $row->resolved_at,
                'opening_evidence' => self::HEARTBEAT_EVIDENCE,
                'latest_evidence' => self::HEARTBEAT_EVIDENCE,
            ]);
        }
        Schema::drop('server_heartbeat_incidents');

        Schema::table('incidents', function (Blueprint $table): void {
            $table->string('fingerprint', 120)->nullable(false)->change();
            $table->unique(['fingerprint', 'active_slot']);
            $table->index('application_id');
        });
    }

    public function down(): void
    {
        Schema::create('server_heartbeat_incidents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->constrained();
            $table->unsignedSmallInteger('active_slot')->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('resolved_at')->nullable();
            $table->unique(['server_id', 'active_slot']);
            $table->index('resolved_at');
        });
        foreach (DB::table('incidents')->where('kind', 'server_heartbeat')->orderBy('id')->cursor() as $row) {
            DB::table('server_heartbeat_incidents')->insert([
                'server_id' => $row->server_id,
                'active_slot' => $row->active_slot,
                'opened_at' => $row->opened_at,
                'resolved_at' => $row->resolved_at,
            ]);
        }
        // Other server incident kinds have no older home and are dropped.
        DB::table('incidents')->where('kind', '!=', 'external_http')->delete();

        Schema::table('incidents', function (Blueprint $table): void {
            $table->dropUnique(['fingerprint', 'active_slot']);
            $table->dropIndex(['application_id']);
            $table->dropConstrainedForeignId('server_id');
            $table->dropColumn(['kind', 'fingerprint']);
        });
        Schema::table('incidents', function (Blueprint $table): void {
            $table->unsignedBigInteger('application_id')->nullable(false)->change();
            $table->unique(['application_id', 'active_slot']);
        });
    }
};
