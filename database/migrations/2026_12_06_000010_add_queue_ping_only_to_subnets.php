<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per scan range: also queue hosts that answer ping but match no credential, as ping-only
 * candidates (#106). Off by default, so existing ranges behave as before. A constant default is a
 * metadata-only change in Postgres, so this doesn't rewrite or long-lock the table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subnets', function (Blueprint $table) {
            $table->boolean('queue_ping_only')->default(false)->after('placement_fill');
        });
    }

    public function down(): void
    {
        Schema::table('subnets', function (Blueprint $table) {
            $table->dropColumn('queue_ping_only');
        });
    }
};
