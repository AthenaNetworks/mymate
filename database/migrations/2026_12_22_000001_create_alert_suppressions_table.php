<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Alert suppressed devices: a device that's still monitored, but whose repeat alerts aren't sent
 * for a while. An alert raised meanwhile is recorded as usual and marked held on its own row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alert_suppressions', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('reason', 500);
            $table->string('source', 20)->default('manual'); // what added it
            $table->jsonb('conditions')->nullable();         // alert types held; null = the default list
            $table->boolean('outage_alert')->default(true);  // still alert if it stays down
            $table->timestamp('starts_at');
            $table->timestamp('expires_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 20)->nullable();    // expired | stopped | paused
            $table->timestamp('settled_at')->nullable();     // the evaluator has dealt with the end
            $table->unsignedBigInteger('created_by')->nullable(); // soft refs to users
            $table->unsignedBigInteger('ended_by')->nullable();
            $table->timestamps();

            $table->index(['device_id', 'ended_at']);
            $table->index('ended_at');
        });
        // One entry in effect per device.
        DB::statement('CREATE UNIQUE INDEX alert_suppressions_one_open ON alert_suppressions (device_id) WHERE ended_at IS NULL');

        Schema::table('alert_events', function (Blueprint $table): void {
            // The entry that held this alert. No foreign key on purpose: an alert that wasn't sent
            // must stay marked so even when the entry goes, or its recovery would be sent.
            $table->unsignedBigInteger('alert_suppression_id')->nullable()->index();
            // When a held alert was sent after all. Held = has a suppression and this is null.
            $table->timestamp('released_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('alert_events', function (Blueprint $table): void {
            $table->dropColumn(['alert_suppression_id', 'released_at']);
        });
        Schema::dropIfExists('alert_suppressions');
    }
};
