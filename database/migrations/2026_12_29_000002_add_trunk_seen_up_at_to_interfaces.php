<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When My Mate first saw a trunk up. Null on a trunk = never, so it isn't in use: an empty slot a
 * switch always lists, or a bond set up ahead of time. Trunks up right now count as seen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interfaces', function (Blueprint $table): void {
            $table->timestamp('trunk_seen_up_at')->nullable();
        });
        DB::table('interfaces')->where('is_aggregate', true)->where('oper_status', 'up')->update(['trunk_seen_up_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('interfaces', function (Blueprint $table): void {
            $table->dropColumn('trunk_seen_up_at');
        });
    }
};
