<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Where the topology check last found each device, and how many reads in a row have agreed. The MAC
 * tables only hold the latest read, and a single read can come back short, so the Topologies page
 * calls something wrong only once two of them say the same. Written by mymate:topology:check.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('topology_reads', function (Blueprint $table) {
            $table->foreignId('device_id')->primary()->constrained('devices')->cascadeOnDelete();
            $table->string('signature', 64); // "<device>:<port>" it was found on
            $table->unsignedInteger('reads')->default(1);
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at'); // when the evidence was read, not when it was checked
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('topology_reads');
    }
};
