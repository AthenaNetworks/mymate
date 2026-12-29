<?php

namespace App\Enums;

/**
 * What an alert policy fires on. The evaluator reconciles the set
 * of currently-active conditions against open `alert_events` (fire new / resolve gone).
 */
enum AlertCondition: string
{
    case DeviceDown = 'device_down';       // a device is unreachable
    case HighUtil = 'high_util';           // a link is at/over a utilisation threshold
    case LowThroughput = 'low_throughput'; // a link's throughput has dropped below a floor
    case InterfaceDown = 'interface_down'; // a port is operationally down while its device is up
    case TrunkPorts = 'trunk_ports';       // a trunk (LACP, bond) has fewer member ports up than expected
    case DeviceUnits = 'device_units';     // one box of an HA pair or chassis stack is down, or they switched over
    case UpgradeFailed = 'upgrade_failed'; // a firmware upgrade failed
    case NewDiscovery = 'new_discovery';   // a new device awaits review
    case BackupFailed = 'backup_failed';   // a device's last config backup failed
    case HighMetric = 'high_metric';       // a device metric (cpu/mem/temp) is at/over a threshold
    case ProbeDown = 'probe_down';         // a service probe (HTTP/TCP) is failing
    case ProbeSlow = 'probe_slow';         // a service probe's response time is over a threshold
    case AgentDown = 'agent_down';         // a remote agent stopped heart-beating (its devices go dark)
    case OpticalPower = 'optical_power';   // an SFP's optical Rx/Tx power is below/above a dBm threshold
    case PollFailed = 'poll_failed';       // SNMP / API polling stopped working while the device answers ping
    case SyslogMatch = 'syslog_match';     // a received syslog message matched a rule (FR-42)
    case ConnectionHealth = 'connection_health'; // an internet connection is worse than it usually is
    case SiteHealth = 'site_health';             // inside a site: restarts, uplink speed drops, slow segments

    public function label(): string
    {
        return match ($this) {
            self::DeviceDown => 'Device down / recovered',
            self::HighUtil => 'Sustained high utilisation',
            self::LowThroughput => 'Low link throughput',
            self::InterfaceDown => 'Interface / port down',
            self::TrunkPorts => 'Trunk lost ports (LACP / bond)',
            self::DeviceUnits => 'Unit problem (HA or chassis)',
            self::UpgradeFailed => 'Upgrade failed',
            self::NewDiscovery => 'New device discovered',
            self::BackupFailed => 'Config backup failed',
            self::HighMetric => 'High device metric (CPU / memory / temperature)',
            self::ProbeDown => 'Service probe down (HTTP / TCP)',
            self::ProbeSlow => 'Service probe slow (high response time)',
            self::AgentDown => 'Remote agent offline',
            self::OpticalPower => 'Fibre optical power (SFP Rx / Tx)',
            self::PollFailed => 'Polling failing (SNMP / API) while up',
            self::SyslogMatch => 'Syslog message matches',
            self::ConnectionHealth => 'Connection health (latency / loss above usual)',
            self::SiteHealth => 'Site health (restarts, uplink speed, slow segments)',
        };
    }
}
