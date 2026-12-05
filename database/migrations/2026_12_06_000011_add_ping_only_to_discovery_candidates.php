<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks a candidate that answered ping but matched no credential, queued because its scan range
 * asks for ping-only hosts (#106). Adding it makes a device monitored by ping alone (poll method
 * none). Existing rows are false: they were all queued for a credential match (or CMR pairing).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('discovery_candidates', function (Blueprint $table) {
            $table->boolean('ping_only')->default(false)->after('detected_method');
        });
    }

    public function down(): void
    {
        Schema::table('discovery_candidates', function (Blueprint $table) {
            $table->dropColumn('ping_only');
        });
    }
};
