<?php

namespace App\Models;

use App\Enums\DiscoveryStatus;
use App\Enums\PollMethod;
use Database\Factories\DiscoveryCandidateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A host the scanner found (the review queue). Never auto-promoted: an operator
 * approves it (-> a `device` carrying `matched_credential` + `detected_method`) or
 * ignores it. `detected_method` is null when the host responded but matched no
 * credential / couldn't be identified. `ping_only` marks such a host queued anyway because its
 * scan range asks for it: adding it makes a device monitored by ping alone.
 */
class DiscoveryCandidate extends Model
{
    /** @use HasFactory<DiscoveryCandidateFactory> */
    use HasFactory;

    protected $fillable = [
        'ip', 'agent_id', 'status', 'sysname', 'detected_method', 'matched_credential_id', 'matched_ssh_credential_id', 'matched_credential_ids', 'first_seen', 'last_seen', 'last_probed_at',
        'source', 'cmr_device_id', 'mac', 'board', 'os', 'ping_only',
    ];

    protected $casts = [
        'status' => DiscoveryStatus::class,
        'detected_method' => PollMethod::class, // nullable - null cast stays null
        'matched_credential_ids' => 'array',
        'ping_only' => 'boolean',
        'first_seen' => 'datetime',
        'last_seen' => 'datetime',
        'last_probed_at' => 'datetime',
    ];

    protected $attributes = [
        'status' => 'new',
        'ping_only' => false,
        'source' => self::SOURCE_SCAN,
    ];

    public const SOURCE_SCAN = 'scan';

    /** Paired with the CMR controller (`cmr-ctrl`) rather than found by a subnet sweep. */
    public const SOURCE_CMR = 'cmr';

    public function isCmr(): bool
    {
        return $this->cmr_device_id !== null;
    }

    /**
     * Whether adding it can make a device: it was identified (a poll or SSH credential matched),
     * it's ping-only by its subnet's choice, or it pairs with CMR, which needs no credential.
     */
    public function isPromotable(): bool
    {
        return $this->detected_method !== null
            || $this->matched_ssh_credential_id !== null
            || $this->ping_only
            || $this->isCmr();
    }

    /** The agent whose subnet sweep found this host, or null for a central scan. A promoted device inherits it. */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function matchedCredential(): BelongsTo
    {
        return $this->belongsTo(Credential::class, 'matched_credential_id');
    }

    public function matchedSshCredential(): BelongsTo
    {
        return $this->belongsTo(Credential::class, 'matched_ssh_credential_id');
    }
}
