<?php

namespace App\Actions\Sites;

use App\Models\NetworkInterface;
use App\Models\SiteLink;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bind or unbind an end of a site-to-site backhaul, or set its role, capacity or media type
 * (GitHub #94). The site pair itself belongs to the OSS import and is not editable here.
 *
 * A bound interface must be on a device at that end's site, and a port can be the end of only
 * one backhaul, in either column. Both are checked inside one transaction with the link and the
 * ports being bound locked, so two edits racing for the same port can't both pass. The partial
 * unique indexes catch the same port twice in one column if anything slips past; that answers
 * 422 as well rather than a 500.
 */
class UpdateSiteLink
{
    /** @param  array<string, mixed>  $data  validated by UpdateSiteLinkRequest */
    public function __invoke(SiteLink $link, array $data): SiteLink
    {
        try {
            DB::transaction(function () use ($link, $data): void {
                $link = SiteLink::query()->lockForUpdate()->findOrFail($link->getKey());
                $this->checkEnds($link, $data);

                $link->fill($data);

                // A hand-picked media type is the operator's from now on; the import stops setting it.
                if (array_key_exists('media_type', $data)) {
                    $link->media_type_manual = $data['media_type'] !== null;
                }

                // Binding a port is an operator confirming where the circuit runs. Unbinding isn't,
                // and with nothing bound any more there is nothing verified.
                if (($data['a_interface_id'] ?? null) !== null || ($data['b_interface_id'] ?? null) !== null) {
                    $link->binding_source = 'manual';
                    $link->verified_at = now();
                }
                $link->forgetVerificationIfUnbound();

                $link->save();
            });
        } catch (UniqueConstraintViolationException) {
            $field = ($data['a_interface_id'] ?? null) !== null ? 'a_interface_id' : 'b_interface_id';

            throw ValidationException::withMessages([$field => 'That interface is already bound to another site link.']);
        }

        return $link->refresh();
    }

    /** @param  array<string, mixed>  $data */
    private function checkEnds(SiteLink $link, array $data): void
    {
        $errors = [];

        foreach (['a_interface_id' => $link->site_a_id, 'b_interface_id' => $link->site_b_id] as $field => $siteId) {
            $interfaceId = $data[$field] ?? null;
            if ($interfaceId === null) {
                continue;
            }

            // Locking the port serialises every edit that wants it until this one commits.
            $interface = NetworkInterface::query()->with('device')->lockForUpdate()->find($interfaceId);
            if ($interface?->device === null || (int) $interface->device->site_id !== (int) $siteId) {
                $errors[$field] = 'That interface is not at this end\'s site.';

                continue;
            }

            $taken = SiteLink::query()
                ->whereKeyNot($link->getKey())
                ->where(fn ($q) => $q->where('a_interface_id', $interfaceId)->orWhere('b_interface_id', $interfaceId))
                ->exists();

            if ($taken) {
                $errors[$field] = 'That interface is already bound to another site link.';
            }
        }

        if (($data['a_interface_id'] ?? null) !== null && ($data['a_interface_id'] ?? null) === ($data['b_interface_id'] ?? null)) {
            $errors['b_interface_id'] = 'The two ends need different interfaces.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
