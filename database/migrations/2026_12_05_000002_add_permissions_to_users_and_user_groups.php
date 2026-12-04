<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Features a restricted operator is let into beyond the maps (App\Support\RestrictedPermissions),
 * granted per operator or per restricted group. A list of feature keys; null means none, which is
 * how every existing account and group starts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('permissions')->nullable();
        });
        Schema::table('user_groups', function (Blueprint $table) {
            $table->json('permissions')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('permissions');
        });
        Schema::table('user_groups', function (Blueprint $table) {
            $table->dropColumn('permissions');
        });
    }
};
