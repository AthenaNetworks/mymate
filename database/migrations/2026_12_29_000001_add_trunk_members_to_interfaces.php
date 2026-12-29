<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which ports belong to which trunk (LACP group, bond, LAG), learned at discovery.
 *
 *  - is_aggregate:           this interface is a trunk
 *  - aggregate_interface_id: the trunk this port is a member of
 *  - members_complete:       trunks only. False when the device can't be trusted to list a member
 *                            that's down, so the list may be short. Null when it isn't a trunk.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interfaces', function (Blueprint $table): void {
            $table->boolean('is_aggregate')->default(false);
            $table->boolean('members_complete')->nullable();
            $table->foreignId('aggregate_interface_id')->nullable()->index()->constrained('interfaces')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('interfaces', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('aggregate_interface_id');
            $table->dropColumn(['is_aggregate', 'members_complete']);
        });
    }
};
