<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Groundwork for the connection health alerts, all additive:
 *
 * - evidence: the numbers behind an alert (now against usual, the windows that breached), so the
 *   alert page can draw its small graphs and explain itself without recomputing anything.
 * - cause: what the alert looks like, e.g. provider, saturated, path_change, flapping, port_speed.
 * - root_event_id: the upstream alert this one is grouped under. A device behind a failing link
 *   points at the link's alert instead of being an alert in its own right.
 * - shadow: recorded by a policy that is being tried out. Never delivered, announced or listed
 *   with the real alerts (see AlertEvent's global scope).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alert_events', function (Blueprint $table): void {
            $table->jsonb('evidence')->nullable()->after('message');
            $table->string('cause', 40)->nullable()->after('evidence');
            $table->foreignId('root_event_id')->nullable()->after('cause')
                ->constrained('alert_events')->nullOnDelete();
            $table->boolean('shadow')->default(false)->after('root_event_id');

            $table->index('root_event_id');
        });
    }

    public function down(): void
    {
        Schema::table('alert_events', function (Blueprint $table): void {
            $table->dropForeign(['root_event_id']);
            $table->dropIndex(['root_event_id']);
            $table->dropColumn(['evidence', 'cause', 'root_event_id', 'shadow']);
        });
    }
};
