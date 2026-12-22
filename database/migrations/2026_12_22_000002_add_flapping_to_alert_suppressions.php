<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What an entry added for flapping needs to be renewed, and to say so to the right people. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alert_suppressions', function (Blueprint $table): void {
            $table->timestamp('last_drop_at')->nullable();
            $table->jsonb('policy_ids')->nullable(); // the policies that saw it flapping
        });
    }

    public function down(): void
    {
        Schema::table('alert_suppressions', function (Blueprint $table): void {
            $table->dropColumn(['last_drop_at', 'policy_ids']);
        });
    }
};
