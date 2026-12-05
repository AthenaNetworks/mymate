<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which of a device's neighbour and MAC tables (LLDP, CDP, bridge forwarding table, ARP cache)
 * the last discovery couldn't read, and why (GitHub #121). Those reads failed silently, so a
 * router whose bridge table always timed out just never placed any hosts. Cleared by the next
 * pass that reads them all. Kept apart from discovery_error, which is about the interfaces.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->text('neighbor_error')->nullable()->after('poll_error');
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn('neighbor_error');
        });
    }
};
