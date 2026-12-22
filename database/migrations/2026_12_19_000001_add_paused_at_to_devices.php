<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a device was paused (`monitored` turned off), so the console can say "paused since 4 Nov".
 * Null for a live device, and for one paused before this column existed (the date is unknown).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table): void {
            $table->timestamp('paused_at')->nullable()->after('monitored');
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table): void {
            $table->dropColumn('paused_at');
        });
    }
};
