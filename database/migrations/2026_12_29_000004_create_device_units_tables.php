<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Devices that are more than one box behind one address: a firewall HA pair, or switch chassis run
 * as one. Each box is a unit, with the ports My Mate can only see per unit, and each change of the
 * active unit is a failover.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_units', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('key', 64);              // serial for an HA unit, member number for a chassis
            $table->unsignedSmallInteger('position');
            $table->string('name');
            $table->string('serial', 64)->nullable();
            $table->string('model')->nullable();
            $table->string('role', 16)->nullable(); // active / standby / member
            $table->string('state', 16);            // up / starting / down / missing / unknown
            $table->boolean('synced')->nullable();
            $table->unsignedBigInteger('uptime_seconds')->nullable();
            $table->timestamp('seen_at')->nullable();  // last seen up
            $table->timestamp('down_since')->nullable();
            $table->boolean('ready')->default(true);
            $table->timestamp('ready_changed_at')->nullable();
            $table->timestamps();
            $table->unique(['device_id', 'key']);
        });

        Schema::create('device_unit_ports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('device_unit_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('if_index');
            $table->string('name');
            $table->boolean('is_link')->default(false); // joins the chassis to each other
            $table->boolean('up');
            $table->timestamp('seen_up_at')->nullable();
            $table->unique(['device_unit_id', 'if_index']);
        });

        Schema::create('device_failovers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_unit_id')->nullable()->constrained('device_units')->nullOnDelete();
            $table->foreignId('to_unit_id')->nullable()->constrained('device_units')->nullOnDelete();
            // The unit that was active before it all started, through any failovers since.
            $table->foreignId('origin_unit_id')->nullable()->constrained('device_units')->nullOnDelete();
            $table->string('from_name');
            $table->string('to_name');
            $table->timestamp('at');
            $table->unsignedInteger('healthy_seconds')->default(0); // longest every unit has been ready since
            $table->index(['device_id', 'at']);
        });

        Schema::table('devices', function (Blueprint $table): void {
            $table->string('units_kind', 16)->nullable(); // ha / chassis
            $table->string('units_mode', 24)->nullable();
            $table->timestamp('units_at')->nullable();
            $table->foreignId('active_unit_id')->nullable()->constrained('device_units')->nullOnDelete();
            $table->string('counters_unit', 64)->nullable(); // whose traffic counters were read last
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('active_unit_id');
            $table->dropColumn(['units_kind', 'units_mode', 'units_at', 'counters_unit']);
        });
        Schema::dropIfExists('device_failovers');
        Schema::dropIfExists('device_unit_ports');
        Schema::dropIfExists('device_units');
    }
};
