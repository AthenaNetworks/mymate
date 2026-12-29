import type { AlertConditionType } from '../types';

/**
 * Every alert policy condition with its label, in the order the policy editor lists them. The
 * policy editor (AlertsView) and Settings > Sounds both use this one list, so a new condition
 * only needs adding here.
 */
export const ALERT_CONDITIONS: { value: AlertConditionType; label: string }[] = [
    { value: 'device_down', label: 'Device down / recovered' },
    { value: 'high_util', label: 'Sustained high utilisation' },
    { value: 'low_throughput', label: 'Low link throughput' },
    { value: 'interface_down', label: 'Interface / port down' },
    { value: 'trunk_ports', label: 'Trunk lost ports (LACP / bond)' },
    { value: 'device_units', label: 'Unit problem (HA or chassis)' },
    { value: 'high_metric', label: 'High device metric (CPU / memory / temperature)' },
    { value: 'connection_health', label: 'Connection health (latency / loss above usual)' },
    { value: 'site_health', label: 'Site health (restarts, uplink speed, slow segments)' },
    { value: 'optical_power', label: 'Fibre optical power (SFP Rx / Tx)' },
    { value: 'upgrade_failed', label: 'Upgrade failed' },
    { value: 'backup_failed', label: 'Config backup failed' },
    { value: 'poll_failed', label: 'Polling failing (SNMP / API) while up' },
    { value: 'syslog_match', label: 'Syslog message matches' },
    { value: 'probe_down', label: 'Service probe down (HTTP / TCP)' },
    { value: 'probe_slow', label: 'Service probe slow (high response time)' },
    { value: 'agent_down', label: 'Remote agent offline' },
    { value: 'new_discovery', label: 'New device discovered' },
];
