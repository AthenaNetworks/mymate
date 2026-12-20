<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Neighbour history for the device page's Neighbors tab: every LLDP / CDP / MNDP neighbour a
 * device has reported, whether or not it's a My Mate device, with when it was first and last seen.
 * One row per (device, protocol, local port, far end + far port), so a re-patched cable leaves its
 * old row behind as history. Plus when each device's neighbour tables were last read in full, which
 * tells a current neighbour from history (what failed is #121's devices.neighbor_error).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('neighbor_sightings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained('devices')->cascadeOnDelete();
            // sha1 of protocol | local port | far end | far port - the row's identity.
            $table->char('identity', 40);
            $table->string('protocol', 8);
            // Our port: matched to an interface where possible, its reported name either way.
            $table->foreignId('interface_id')->nullable()->constrained('interfaces')->nullOnDelete();
            $table->string('local_port')->nullable();
            $table->string('remote_chassis_id', 64)->nullable();
            $table->string('remote_name')->nullable();
            $table->json('remote_ports')->nullable();
            $table->string('remote_ip', 45)->nullable();
            // The My Mate device at the far end, when it could be told.
            $table->foreignId('remote_device_id')->nullable()->constrained('devices')->nullOnDelete();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at')->index();
            $table->unique(['device_id', 'identity']);
            $table->index('remote_device_id');
        });

        Schema::table('devices', function (Blueprint $table) {
            $table->timestamp('neighbors_read_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('neighbor_sightings');
        Schema::table('devices', function (Blueprint $table) {
            $table->dropColumn('neighbors_read_at');
        });
    }
};
