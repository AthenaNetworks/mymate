<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The site a discovery range's devices are at. A device added from the range's results is put
 * there (site_source "discovery"), the way it already goes on the range's map. Deleting the site
 * only clears the link; the range keeps scanning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subnets', function (Blueprint $table) {
            $table->foreignId('site_id')->nullable()->after('map_id')->constrained('sites')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('subnets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('site_id');
        });
    }
};
