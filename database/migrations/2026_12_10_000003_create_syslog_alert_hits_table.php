<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Syslog alert rules (FR-42, Phase 61). The receiver matches each stored batch against the
 * enabled `syslog_match` alert policies and keeps one row per policy and subject (a device, or an
 * unmatched sender IP) describing the current burst of matches. The alert evaluator turns live
 * rows into alerts; old rows are pruned with the partition maintenance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('syslog_alert_hits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('alert_policy_id')->constrained('alert_policies')->cascadeOnDelete();
            $table->string('subject_key', 64); // device:{id} or sender:{ip}
            $table->foreignId('device_id')->nullable()->constrained('devices')->nullOnDelete();
            $table->string('source_ip', 45);
            $table->timestamp('first_match_at', 3); // start of the current burst
            $table->timestamp('last_match_at', 3);
            $table->unsignedInteger('match_count'); // matches in the current burst
            $table->text('last_message');
            $table->timestamps();

            $table->unique(['alert_policy_id', 'subject_key']);
            $table->index('last_match_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('syslog_alert_hits');
    }
};
