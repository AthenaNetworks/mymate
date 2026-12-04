<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a scoped alert policy takes its devices over from a fleet-wide policy for the same
 * condition (GitHub #32). Null = decide from the scope: a policy with include rules takes over,
 * one that only excludes ("everything except access points") doesn't. True / false force it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alert_policies', function (Blueprint $table) {
            $table->boolean('overrides_fleet_wide')->nullable()->after('scope');
        });
    }

    public function down(): void
    {
        Schema::table('alert_policies', function (Blueprint $table) {
            $table->dropColumn('overrides_fleet_wide');
        });
    }
};
