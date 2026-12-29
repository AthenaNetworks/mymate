<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * MLAG: one trunk whose cables go to two switches that act as a pair. Read from the RouterOS API
 * only, so both stay empty on a device without a RouterOS login.
 *
 *  - mlag_id:        trunks only. The trunk with the same id on the other switch of the pair is the
 *                    other half of it.
 *  - mlag_peer_port: this port leads to the other switch of the pair.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('interfaces', function (Blueprint $table): void {
            $table->unsignedInteger('mlag_id')->nullable();
            $table->boolean('mlag_peer_port')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('interfaces', function (Blueprint $table): void {
            $table->dropColumn(['mlag_id', 'mlag_peer_port']);
        });
    }
};
