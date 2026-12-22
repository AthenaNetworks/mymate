<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each device's and each WAN port's "usual" figures, rebuilt nightly by
 * App\Actions\Baselines\BuildBaselines (`mymate:baselines:build`). The connection health alerts
 * compare live windows against these instead of fixed thresholds.
 *
 * One row per device / interface, replaced on every run. No history is kept: the raw samples
 * and the rollups already are the history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_baselines', function (Blueprint $table): void {
            $table->foreignId('device_id')->primary()->constrained()->cascadeOnDelete();
            $table->timestamp('window_from');
            $table->timestamp('window_to');
            $table->unsignedInteger('samples');      // ping samples that got a reply
            $table->unsignedInteger('down_samples'); // ping samples with 100% loss
            // Latency over every answered sample (ms).
            $table->double('rtt_p10');
            $table->double('rtt_p50');
            $table->double('rtt_p90');
            // The latency floor: the fastest 10% of each 10-minute window, then summarised across
            // the windows. Spikes don't move it, a slower path does.
            $table->unsignedInteger('windows');
            $table->double('floor_p50');
            $table->double('floor_p95');
            $table->double('floor_mad'); // median absolute deviation of the window floors
            // Loss over the answered samples only, so outages don't count as loss (%).
            $table->double('loss_pct');
            $table->double('jitter_p50')->nullable();
            $table->timestamp('computed_at');
        });

        Schema::create('interface_baselines', function (Blueprint $table): void {
            $table->foreignId('interface_id')->primary()->constrained('interfaces')->cascadeOnDelete();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('speed_mbps')->nullable(); // negotiated speed when the baseline was built
            $table->unsignedSmallInteger('days');              // days with traffic data in the window
            // Busiest direction's peak per day, from the hourly rollup (bits per second).
            $table->double('peak_bps_p50');
            $table->double('peak_bps_max');
            $table->timestamp('computed_at');

            $table->index('device_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interface_baselines');
        Schema::dropIfExists('device_baselines');
    }
};
