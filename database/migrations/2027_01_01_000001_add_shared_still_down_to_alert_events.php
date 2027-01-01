<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Devices that outlast the recovery wait together are in one STILL DOWN message, and share its
 * recovery messages. Each still has an alert of its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alert_events', function (Blueprint $table): void {
            $table->unsignedBigInteger('counted_by_event_id')->nullable(); // the earlier alert whose DOWN already counted this device
            $table->json('sent_with')->nullable();                         // device ids in the same STILL DOWN message, this one included
        });
    }

    public function down(): void
    {
        Schema::table('alert_events', function (Blueprint $table): void {
            $table->dropColumn(['counted_by_event_id', 'sent_with']);
        });
    }
};
