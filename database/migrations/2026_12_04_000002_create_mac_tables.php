<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The MAC tables read on each discovery pass (#106), for placing hosts that don't speak LLDP on
 * their switch port:
 *
 *  - `fdb_entries`: which port a switch has learned each MAC on (BRIDGE-MIB / Q-BRIDGE-MIB, or
 *    RouterOS bridge hosts).
 *  - `arp_entries`: a router's IPv4 address => MAC cache, so a device's mgmt_ip gives its MAC.
 *
 * A device's rows are replaced whole each time it's read, so `seen_at` says how fresh they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fdb_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained('devices')->cascadeOnDelete();
            $table->foreignId('interface_id')->constrained('interfaces')->cascadeOnDelete();
            $table->string('mac', 17)->index();
            $table->integer('vlan')->nullable();
            $table->timestamp('seen_at');
            $table->index(['device_id', 'interface_id']);
            $table->index('interface_id');
        });

        Schema::create('arp_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained('devices')->cascadeOnDelete();
            $table->string('ip', 45)->index();
            $table->string('mac', 17)->index();
            $table->timestamp('seen_at');
            $table->index('device_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('arp_entries');
        Schema::dropIfExists('fdb_entries');
    }
};
