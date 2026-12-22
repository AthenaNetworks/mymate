<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DeviceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'alias' => $this->alias,
            'mgmt_ip' => $this->mgmt_ip,
            // Local address the up/down ping is sent FROM; null = the global default.
            'ping_source' => $this->ping_source,
            'poll_method' => $this->poll_method->value,
            'monitored' => (bool) $this->monitored,
            'looking_glass' => (bool) $this->looking_glass,
            'status' => $this->status->value,
            'last_change' => $this->last_change,
            // Set while the device is alert suppressed: still monitored, its repeat alerts not sent.
            'alert_suppression' => $this->whenLoaded('alertSuppression', fn () => $this->alertSuppression === null ? null : [
                'id' => $this->alertSuppression->id,
                'reason' => $this->alertSuppression->reason,
                'source' => $this->alertSuppression->source,
                'starts_at' => $this->alertSuppression->starts_at,
                'expires_at' => $this->alertSuppression->expires_at,
            ]),
            'map_x' => $this->map_x,
            'map_y' => $this->map_y,
            // How many maps the device is placed on (0 = hidden from every map). Only present
            // on the list/show endpoints, which count the relation; other responses omit it.
            'maps_count' => $this->whenCounted('mapPositions'),
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'geo_source' => $this->geo_source,
            // What the device's own SNMP / RouterOS location advertises, kept even under a manual
            // pin so the editor can offer to hand the device back to it (GitHub #22).
            'snmp_latitude' => $this->snmp_latitude,
            'snmp_longitude' => $this->snmp_longitude,
            // Site placement: a site carries coordinates once and every device at it inherits
            // them at read time, so assigning a site places a whole tower's worth of gear
            // without copying coordinates onto each row.
            'site_id' => $this->site_id,
            'site_name' => $this->whenLoaded('site', fn () => $this->site?->name),
            'site_source' => $this->site_source,
            // Effective coordinates for the geo map (GitHub #21): own coords, else the site's,
            // else inherited from the uplink parent. Populated by DeviceGeo::apply; responses
            // that skip it fall back to the device's own coords.
            'geo_latitude' => $this->geo_latitude ?? $this->latitude,
            'geo_longitude' => $this->geo_longitude ?? $this->longitude,
            'geo_inherited' => (bool) ($this->geo_inherited ?? false),
            'credential_id' => $this->credential_id,
            'ssh_credential_id' => $this->ssh_credential_id,
            'routeros_credential_id' => $this->routeros_credential_id,
            'agent_id' => $this->agent_id,
            // NOC-console metadata.
            'device_type' => $this->device_type?->value ?? 'unknown',
            'icon' => $this->icon,
            'icon_color' => $this->icon_color,
            'parent_device_id' => $this->parent_device_id,
            'parent_name' => $this->parent?->name,
            'vendor' => $this->vendor,
            'model' => $this->model,
            'serial' => $this->serial,
            'cpu' => $this->cpu,
            'ram_bytes' => $this->ram_bytes,
            'arch' => $this->arch,
            'uptime_seconds' => $this->uptime_seconds,
            'uptime_at' => $this->uptime_at,
            // Firmware upgrade tracking.
            'os_version' => $this->os_version,
            'latest_version' => $this->latest_version,
            'upgrade_status' => $this->upgrade_status?->value,
            'upgrade_message' => $this->upgrade_message,
            'upgrade_at' => $this->upgrade_at,
            'up_to_date' => $this->os_version !== null
                && $this->latest_version !== null
                && $this->os_version === $this->latest_version,
            // Automatic syslog setup (FR-43): pending / configured / failed, or null.
            'syslog_setup_status' => $this->syslog_setup_status,
            'syslog_setup_message' => $this->syslog_setup_message,
            'syslog_setup_at' => $this->syslog_setup_at,
            // Interface-discovery visibility.
            'discovery_error' => $this->discovery_error,
            'discovered_at' => $this->discovered_at,
            // Why the last SNMP / API poll failed, null once one works again (#106).
            'poll_error' => $this->poll_error,
            // Which neighbour / MAC tables the last discovery couldn't read and why (#121).
            'neighbor_error' => $this->neighbor_error,
            // Resource metrics (latest poll) - the map tile can show any of these.
            'cpu_pct' => $this->cpu_pct,
            'mem_used_pct' => $this->mem_used_pct,
            'temp_c' => $this->temp_c,
            'metrics_at' => $this->metrics_at,
            // Per-processor load [{index, load_pct}] for the device page. Single device reads only,
            // a map's worth of 64 core routers would make every list payload fat for nothing.
            'cpu_loads' => $this->when(
                $request->routeIs('devices.show'),
                fn () => array_values(array_filter((array) ($this->cpu_loads ?? []), 'is_array')),
            ),
            'signal_dbm' => $this->signal_dbm,
            'snr_db' => $this->snr_db,
            'ccq_pct' => $this->ccq_pct,
            'wireless_clients' => $this->wireless_clients,
            'ospf_neighbors' => $this->ospf_neighbors,
            'rtt_ms' => $this->rtt_ms,
            'loss_pct' => $this->loss_pct,
            'ping_at' => $this->ping_at,
            'latency_good_ms' => $this->latency_good_ms,
            'latency_bad_ms' => $this->latency_bad_ms,
            // Config-backup mirror - last run cached from Rusted.
            'backup_enabled' => (bool) $this->backup_enabled,
            'backup_driver' => $this->backup_driver,
            'backup_status' => $this->backup_status?->value,
            'backup_message' => $this->backup_message,
            'backup_at' => $this->backup_at,
            'backup_commit' => $this->backup_commit,
            // CMR controller mirror (null id = not a CMR device). Refreshed by the minute sync.
            'cmr' => $this->cmr_device_id === null ? null : [
                'device_id' => $this->cmr_device_id,
                'mac' => $this->cmr_mac,
                'board' => $this->cmr_board,
                'os' => $this->cmr_os,
                'connected' => (bool) $this->cmr_connected,
                'remote_addr' => $this->cmr_remote_addr,
                'first_seen' => $this->cmr_first_seen,
                'last_seen' => $this->cmr_last_seen,
            ],
        ];
    }
}
