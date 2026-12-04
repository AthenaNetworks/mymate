<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why the last SNMP / RouterOS API poll of a device failed, cleared by the next one that works
 * (GitHub #106). A device whose credential stopped working stayed green on ping with its ports
 * frozen, and nothing said so. When the last good poll was is read from its ports' `last_ts`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->text('poll_error')->nullable()->after('discovery_error');
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn('poll_error');
        });
    }
};
