<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an outage's messages have said so far about the devices behind the one that's down, so
 * each recovery message can count from the last one ("2 of 6 back", then "4 of 4").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alert_events', function (Blueprint $table): void {
            $table->json('dependents')->nullable();           // device ids its DOWN counted
            $table->json('recovery_waiting')->nullable();     // ids still down at the last recovery message; null = no more updates
            $table->timestamp('recovery_updated_at')->nullable();
            $table->boolean('still_down')->default(false);    // an earlier DOWN already counted this device
        });
    }

    public function down(): void
    {
        Schema::table('alert_events', function (Blueprint $table): void {
            $table->dropColumn(['dependents', 'recovery_waiting', 'recovery_updated_at', 'still_down']);
        });
    }
};
