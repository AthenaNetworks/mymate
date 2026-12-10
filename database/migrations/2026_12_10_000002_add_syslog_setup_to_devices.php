<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automatic syslog setup (FR-43): where My Mate got to pushing the logging config to a MikroTik.
 * Status is null (never tried / removed), pending, configured or failed; the message says what
 * was set, or why it couldn't be.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table): void {
            $table->string('syslog_setup_status', 16)->nullable();
            $table->string('syslog_setup_message')->nullable();
            $table->timestamp('syslog_setup_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table): void {
            $table->dropColumn(['syslog_setup_status', 'syslog_setup_message', 'syslog_setup_at']);
        });
    }
};
