<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What an admin decided by hand about a device on the Topologies page: that its record is right
 * though the network can't show it (confirmed) or shows something else (intended), or that it isn't
 * worth a look for now (dismissed). It holds what was recorded and found at the time, since it only
 * counts while that stands.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('topology_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->unique()->constrained('devices')->cascadeOnDelete();
            $table->string('kind', 16); // confirmed, intended or dismissed
            $table->string('note', 200)->nullable();
            $table->jsonb('place')->nullable(); // where it was said to be, when that isn't all in the record
            $table->jsonb('snapshot'); // App\Services\Topology\TopologyCheck::snapshot()
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('marked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('topology_marks');
    }
};
