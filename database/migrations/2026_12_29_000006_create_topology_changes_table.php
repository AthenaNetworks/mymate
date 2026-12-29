<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links and parents changed from the Topologies page: one row per device, with what was recorded
 * before, so it can be put back. The rows accepted together share a batch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('topology_changes', function (Blueprint $table) {
            $table->id();
            $table->uuid('batch')->index();
            $table->foreignId('device_id')->index()->constrained('devices')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->jsonb('changes'); // App\Actions\Topology\ChangeTopology writes and reads these
            $table->timestamp('undone_at')->nullable();
            $table->foreignId('undone_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('topology_changes');
    }
};
