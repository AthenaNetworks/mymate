<?php

use App\Enums\AgentStatus;
use App\Jobs\ManageHistoryPartitionsJob;
use App\Models\Agent;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Recent history: keep the interface_samples daily partitions rolling +
// drop expired ones. The mymate:loop daemon also does this on its own cadence; this
// is the standard scheduler path for deployments running `schedule:work`.
Schedule::job(new ManageHistoryPartitionsJob)->daily()->name('history-partitions')->withoutOverlapping();

// Long-term history (GitHub #28): roll closed raw buckets up into the 5m / 1h tiers. Each run
// is time-boxed and picks up where the last stopped, which is also how an upgrade backfills the
// raw history it already has. Its own process so a long catch-up never holds up the scheduler;
// the overlap lock expires after 15 min so a killed run can't wedge it for a day.
Schedule::command('mymate:history:rollup')->everyFiveMinutes()->name('history-rollup')
    ->withoutOverlapping(15)->runInBackground();

// Device config backups: nightly, fan out one backup job per
// backup-enabled device onto the isolated `backup` queue (the SSH capture runs in the
// Rusted sidecar). Off-peak so a slow fleet-wide sweep doesn't compete with the day.
// Runs hourly; the command fires only when the operator-configured cadence
// (App\Support\BackupSchedule, editable on the Backups page) is due - so changing the
// schedule takes effect without restarting the scheduler.
Schedule::command('mymate:backup:run --scheduled')->hourly()->name('device-backups')->withoutOverlapping();

// CMR controller: pull what the cmr-ctrl sidecar has paired into the review queue / device mirror.
// A no-op until it's turned on in Settings. Its own process so a slow daemon never holds up the
// scheduler; the HTTP calls are capped at mymate.cmr.timeout.
Schedule::command('mymate:cmr:sync')->everyMinute()->name('cmr-sync')->withoutOverlapping(5)->runInBackground();

// Host link suggestions (#106): match ARP-resolved MACs against the switches' forwarding tables,
// which discovery refreshes every ~10 minutes. Cheap: a few indexed queries over those tables.
Schedule::command('mymate:links:suggest-hosts')->everyTenMinutes()->name('host-link-suggestions')->withoutOverlapping(10);

// Sweep cached RouterOS upgrade packages past the retention window (default 90 days).
Schedule::command('mymate:routeros:prune-packages')->daily()->name('routeros-package-prune')->withoutOverlapping();

// Dude imports: remove uploaded databases and the CSVs extracted from them (device logins and SNMP
// communities in clear text) that outlived their run - a killed worker, a lost job, leftovers from
// older versions. The job cleans up after itself; this is the net under it, so it runs often.
Schedule::command('mymate:imports:prune')->hourly()->name('import-file-prune')->withoutOverlapping();

// Reconcile targets abandoned by a worker timeout. The target claim is durable, so this keeps a
// killed worker from leaving a run permanently stuck in `running`.
Schedule::command('mymate:command-runs:reconcile')->everyMinute()->name('command-run-reconcile')->withoutOverlapping();

// Command output may contain router credentials or other sensitive values. Keep the audit row but
// enforce a bounded retention window for captured output and error text.
Schedule::command('mymate:command-runs:prune-output')->daily()->name('command-output-prune')->withoutOverlapping();

// Resolved outages and alert events past their retention (MYMATE_OUTAGES_RETENTION_DAYS /
// MYMATE_ALERT_EVENTS_RETENTION_DAYS). Both default to 0 = keep forever, when these do nothing.
// The setting only, no filters; --force because nobody is there to answer the prompt.
Schedule::command('mymate:outages:prune-resolved --force')->daily()->name('outage-prune')->withoutOverlapping();
Schedule::command('mymate:alerts:prune-resolved --force')->daily()->name('alert-event-prune')->withoutOverlapping();

// Reap silent agents. A connected agent heartbeats via the hub keepalive every ~30s; if an
// "online" one hasn't been heard from in 90s its socket is dead (e.g. a blackholed link that
// never sent a TCP close, which the raised /agent proxy timeout would otherwise mask for up to
// an hour) - flip it offline so the UI and job dispatch don't treat a gone agent as connected.
Schedule::call(function () {
    Agent::query()
        ->where('status', AgentStatus::Online)
        ->where('last_seen_at', '<', now()->subSeconds(90))
        ->update(['status' => AgentStatus::Offline]);
})->everyMinute()->name('agent-reap-stale')->withoutOverlapping();
