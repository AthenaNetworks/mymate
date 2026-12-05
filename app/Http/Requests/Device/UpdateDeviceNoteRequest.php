<?php

namespace App\Http\Requests\Device;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Set or clear a device's note (GitHub #122). Admins always may; anyone else needs the
 * `devices.note` permission from a role whose maps (if it has any) hold this device.
 */
class UpdateDeviceNoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        $device = $this->route('device');

        return $this->user() !== null && $device !== null
            && $this->user()->hasPermissionOnDevice('devices.note', $device);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // present: an empty note (sent as null) clears it.
            'note' => ['present', 'nullable', 'string', 'max:5000'],
        ];
    }
}
