<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A backhaul link between two sites (see the create_site_links_table migration). Imported from
 * the OSS that owns the backbone topology so the geo map draws real tower-to-tower links.
 *
 * Since GitHub #94 a link may also be bound to the interfaces that carry the circuit, so its
 * live state, throughput and capacity can be derived. `role` records where the circuit is *meant*
 * to be; it is never rewritten by what the pollers see. The binding, role, capacity and a
 * hand-picked media type belong to the operator: the OSS re-import leaves them alone.
 */
class SiteLink extends Model
{
    /** Intended role of the circuit in the backbone - documentation, not a live fact. */
    public const ROLES = ['primary', 'backup', 'unknown'];

    /** Where a binding came from: `import` = the OSS pair alone, `manual` = an operator bound an end. */
    public const BINDING_SOURCES = ['import', 'manual'];

    protected $fillable = [
        'site_a_id', 'site_b_id', 'media_type', 'external_ref',
        'a_interface_id', 'b_interface_id', 'role',
        'capacity_ab_mbps', 'capacity_ba_mbps',
        'binding_source', 'verified_at', 'media_type_manual',
    ];

    protected $casts = [
        'capacity_ab_mbps' => 'integer',
        'capacity_ba_mbps' => 'integer',
        'verified_at' => 'datetime',
        'media_type_manual' => 'boolean',
    ];

    /**
     * What SiteLinkLiveness reads, for eager loading. The bound devices are loaded past the
     * restricted-operator visibility scope so a hidden end still counts towards the state (a
     * hidden router that is down still takes the link down); callers decide what to return.
     *
     * @return array<int|string, mixed>
     */
    public static function livenessRelations(): array
    {
        $device = fn ($q) => $q->withoutGlobalScope('visibility');

        return ['siteA', 'siteB', 'aInterface.device' => $device, 'bInterface.device' => $device];
    }

    public function siteA(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_a_id');
    }

    public function siteB(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_b_id');
    }

    public function aInterface(): BelongsTo
    {
        return $this->belongsTo(NetworkInterface::class, 'a_interface_id');
    }

    public function bInterface(): BelongsTo
    {
        return $this->belongsTo(NetworkInterface::class, 'b_interface_id');
    }

    /**
     * The A-end interface, while its device is still at site A. A device can move site after it
     * was bound (an edit, the site assignment pass); its port then no longer carries this link,
     * so it reads as unbound until the next import clears it or an operator re-binds.
     */
    public function aEnd(): ?NetworkInterface
    {
        return self::atSite($this->aInterface, $this->site_a_id);
    }

    /** The B-end interface, while its device is still at site B. */
    public function bEnd(): ?NetworkInterface
    {
        return self::atSite($this->bInterface, $this->site_b_id);
    }

    /**
     * Whether a restricted operator who sees $visibleDeviceIds (flipped: id => anything) may see
     * the bound ends: every bound interface's device must be one of theirs.
     *
     * @param  array<int, mixed>  $visibleDeviceIds
     */
    public function endsVisibleTo(array $visibleDeviceIds): bool
    {
        foreach ([$this->aInterface, $this->bInterface] as $interface) {
            if ($interface !== null && ! isset($visibleDeviceIds[(int) $interface->device_id])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Drop a binding whose device has moved off that end's site, and forget the verification
     * once nothing is bound. Returns whether anything changed (the caller saves).
     */
    public function clearMovedBindings(): bool
    {
        if ($this->a_interface_id !== null && $this->aEnd() === null) {
            $this->a_interface_id = null;
            $this->setRelation('aInterface', null);
        }
        if ($this->b_interface_id !== null && $this->bEnd() === null) {
            $this->b_interface_id = null;
            $this->setRelation('bInterface', null);
        }
        $this->forgetVerificationIfUnbound();

        return $this->isDirty(['a_interface_id', 'b_interface_id', 'binding_source', 'verified_at']);
    }

    /** With no end bound there is nothing verified: back to a plain imported pair. */
    public function forgetVerificationIfUnbound(): void
    {
        if ($this->a_interface_id === null && $this->b_interface_id === null) {
            $this->binding_source = 'import';
            $this->verified_at = null;
        }
    }

    /**
     * A->B effective capacity (Mbps): the link's own override, else the slower of the two bound
     * interfaces, else the default circuit speed when at least one end is bound. Null when
     * neither end is bound - there is no throughput to scale, so the map keeps it neutral.
     * Same rules as {@see Link::effAbMbps()} for device links.
     */
    public function effCapacityAbMbps(): ?int
    {
        return $this->capacity_ab_mbps ?? $this->capacityFromEnds();
    }

    /** B->A effective capacity (Mbps): override, else A->B (symmetric fallback). */
    public function effCapacityBaMbps(): ?int
    {
        return $this->capacity_ba_mbps ?? $this->capacityFromEnds();
    }

    private function capacityFromEnds(): ?int
    {
        $a = $this->aEnd();
        $b = $this->bEnd();
        $speeds = array_filter(
            [$a?->speed_mbps, $b?->speed_mbps],
            fn (?int $s): bool => $s !== null && $s > 0,
        );

        if ($speeds !== []) {
            return (int) min($speeds);
        }

        // At least one real interface but no known speed -> assume the default circuit speed.
        if ($a !== null || $b !== null) {
            return (int) config('mymate.links.default_speed_mbps', 1000);
        }

        return null;
    }

    private static function atSite(?NetworkInterface $interface, ?int $siteId): ?NetworkInterface
    {
        $deviceSite = $interface?->device?->site_id;

        return $deviceSite !== null && (int) $deviceSite === (int) $siteId ? $interface : null;
    }
}
