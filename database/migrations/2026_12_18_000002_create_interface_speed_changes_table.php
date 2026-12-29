<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Port speed history. interfaces.speed_mbps only holds the speed discovery read last, so a port
 * that renegotiated from 1000 to 100 Mb/s left no trace of having been faster. Each row here is a
 * negotiated speed a port moved to (App\Actions\Polling\RecordSpeedChange).
 *
 * A row with no old speed is the first speed seen for that port. Existing ports are seeded with
 * one such row now, so the first real change after the upgrade already has something to compare
 * against.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('interface_speed_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('interface_id')->constrained('interfaces')->cascadeOnDelete();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('old_speed_mbps')->nullable(); // null: first speed seen
            $table->unsignedInteger('new_speed_mbps');
            $table->timestamp('changed_at');

            $table->index(['interface_id', 'changed_at']);
            $table->index('changed_at');
        });

        DB::statement(<<<'SQL'
            INSERT INTO interface_speed_changes (interface_id, device_id, old_speed_mbps, new_speed_mbps, changed_at)
            SELECT id, device_id, NULL, speed_mbps, now()::timestamp(0)
            FROM interfaces
            WHERE speed_mbps > 0
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('interface_speed_changes');
    }
};
