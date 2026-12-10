<?php

namespace App\Actions\Syslog;

use App\Models\Device;
use App\Services\RouterOs\RouterOsClient;
use App\Services\RouterOs\RouterOsClientException;
use App\Services\RouterOs\RouterOsConnection;
use App\Services\RouterOs\RouterOsTarget;
use App\Support\SyslogSettings;

/**
 * Points a MikroTik's logging at My Mate over the RouterOS API, or takes that back out (FR-43).
 *
 * Everything My Mate adds hangs off one logging action named `mymate`: the action itself, and
 * logging rules whose action is `mymate`. So enabling is idempotent (the action is updated, only
 * missing topics are added) and disabling removes exactly those, never the operator's own
 * logging.
 *
 * Runs from ConfigureDeviceSyslogJob, never in a web request. Records the outcome on the device
 * (syslog_setup_status / _message / _at) so the device page can say what happened.
 */
class ConfigureDeviceSyslog
{
    public const ACTION_NAME = 'mymate';

    /** The topics forwarded: everything but debug. */
    public const TOPICS = ['info', 'warning', 'error', 'critical'];

    public function __construct(private RouterOsClient $client, private SyslogSettings $settings) {}

    /**
     * Why $device can't be set up automatically, or null when it can.
     *
     * @param  array{advertise_address:?string, advertise_port:int, auto_setup:bool}|null  $settings
     */
    public static function ineligibleReason(Device $device, ?array $settings = null): ?string
    {
        $settings ??= app(SyslogSettings::class)->get();
        if ($settings['advertise_address'] === null) {
            return 'Set the syslog address first (Syslog, Setup tab).';
        }
        if ($device->mgmt_ip === null || $device->mgmt_ip === '') {
            return 'The device has no management IP.';
        }
        if ($device->agent_id !== null) {
            return "It's polled through a remote agent, which can't set up syslog yet. Set it up by hand.";
        }
        if (RouterOsTarget::forConfig($device) === null) {
            return 'No RouterOS API login on the device. Add a RouterOS credential to it first.';
        }

        return null;
    }

    /** @return array{status:string, message:string} */
    public function __invoke(Device $device, bool $enable): array
    {
        $settings = $this->settings->get();
        // Removing doesn't need to know where syslog would go.
        $reason = self::ineligibleReason($device, $enable ? $settings : ['advertise_address' => '-'] + $settings);
        if ($reason !== null) {
            return $this->record($device, 'failed', $reason);
        }

        $target = RouterOsTarget::forConfig($device);
        try {
            $conn = $this->client->open($target);
        } catch (RouterOsClientException $e) {
            return $this->record($device, 'failed', "Couldn't reach the RouterOS API on {$target->host}:{$target->port}. Is the API service enabled and allowed from this server?");
        }

        try {
            return $enable
                ? $this->enable($device, $conn, (string) $settings['advertise_address'], $settings['advertise_port'])
                : $this->disable($device, $conn);
        } catch (RouterOsClientException $e) {
            return $this->record($device, 'failed', $this->explain($e->getMessage()));
        } finally {
            $conn->close();
        }
    }

    /** @return array{status:string, message:string} */
    private function enable(Device $device, RouterOsConnection $conn, string $address, int $port): array
    {
        $ip = (string) $device->mgmt_ip;
        $params = [
            'target' => 'remote',
            'remote' => $address,
            'remote-port' => (string) $port,
            'syslog-facility' => 'daemon',
        ];
        // Only pin the source address when it's really on the router: behind NAT the management
        // IP isn't, and RouterOS would send from an address it doesn't have.
        $sourcePinned = $this->hasAddress($conn, $ip);
        if ($sourcePinned) {
            $params['src-address'] = $ip;
        }

        $existing = $this->findAction($conn);
        $write = fn (array $format): array => $existing !== null
            ? $conn->query('/system/logging/action/set', ['.id' => $existing] + $params + $format)
            : $conn->query('/system/logging/action/add', ['name' => self::ACTION_NAME] + $params + $format);

        // RouterOS 7.18+ calls it remote-log-format; older versions only know bsd-syslog.
        $error = self::trap($write(['remote-log-format' => 'syslog']));
        if ($error !== null && preg_match('/unknown parameter|expected end of command|no such/i', $error)) {
            $error = self::trap($write(['bsd-syslog' => 'yes']));
        }
        if ($error !== null) {
            return $this->record($device, 'failed', $this->explain($error));
        }

        $have = [];
        foreach ($conn->query('/system/logging/print') as $rule) {
            if (($rule['action'] ?? null) === self::ACTION_NAME) {
                $have[] = (string) ($rule['topics'] ?? '');
            }
        }
        foreach (array_diff(self::TOPICS, $have) as $topic) {
            $error = self::trap($conn->query('/system/logging/add', ['action' => self::ACTION_NAME, 'topics' => $topic]));
            if ($error !== null) {
                return $this->record($device, 'failed', $this->explain($error));
            }
        }

        $where = str_contains($address, ':') ? "[{$address}]:{$port}" : "{$address}:{$port}";

        return $this->record($device, 'configured', $sourcePinned
            ? "Sending info, warning, error and critical logs to {$where} from {$ip}."
            : "Sending info, warning, error and critical logs to {$where}. {$ip} isn't an address on the router (NAT?), so it sends from its outgoing interface: assign that sender to this device on the Senders tab if it shows as unmatched.");
    }

    /** @return array{status:string, message:string} */
    private function disable(Device $device, RouterOsConnection $conn): array
    {
        foreach ($conn->query('/system/logging/print') as $rule) {
            if (($rule['action'] ?? null) === self::ACTION_NAME && isset($rule['.id'])) {
                $error = self::trap($conn->query('/system/logging/remove', ['.id' => $rule['.id']]));
                if ($error !== null) {
                    return $this->record($device, 'failed', $this->explain($error));
                }
            }
        }
        $id = $this->findAction($conn);
        if ($id !== null) {
            $error = self::trap($conn->query('/system/logging/action/remove', ['.id' => $id]));
            if ($error !== null) {
                return $this->record($device, 'failed', $this->explain($error));
            }
        }

        return $this->record($device, null, 'Removed My Mate\'s logging from the router.');
    }

    private function findAction(RouterOsConnection $conn): ?string
    {
        foreach ($conn->query('/system/logging/action/print') as $action) {
            if (($action['name'] ?? null) === self::ACTION_NAME && isset($action['.id'])) {
                return (string) $action['.id'];
            }
        }

        return null;
    }

    private function hasAddress(RouterOsConnection $conn, string $ip): bool
    {
        $menu = str_contains($ip, ':') ? '/ipv6/address/print' : '/ip/address/print';
        try {
            foreach ($conn->query($menu) as $row) {
                if (strtok((string) ($row['address'] ?? ''), '/') === $ip) {
                    return true;
                }
            }
        } catch (RouterOsClientException) {
            // Can't tell (no policy to read addresses): leave the source to the router.
        }

        return false;
    }

    /**
     * The error in a reply, if it is one. A refused command comes back as a single row carrying
     * a `message` (RouterOS `!trap`), where a successful add/set/remove has none.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public static function trap(array $rows): ?string
    {
        foreach ($rows as $row) {
            if (isset($row['message']) && ! isset($row['.id'])) {
                return (string) $row['message'];
            }
        }

        return null;
    }

    private function explain(string $error): string
    {
        if (preg_match('/permission/i', $error)) {
            return "The router refused the change: the API login can't write config (it needs a group with the write policy). Router said: {$error}";
        }

        return 'The router refused the change: '.mb_substr($error, 0, 200);
    }

    /** @return array{status:string, message:string} */
    private function record(Device $device, ?string $status, string $message): array
    {
        $device->forceFill([
            'syslog_setup_status' => $status,
            'syslog_setup_message' => mb_substr($message, 0, 255),
            'syslog_setup_at' => now(),
        ])->save();

        return ['status' => $status ?? 'removed', 'message' => $message];
    }
}
