<?php

namespace App\Http\Requests\Device;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Move a device's pin on the geo map (GitHub #122). Admins always may; anyone else needs the
 * `devices.location` permission from a role whose maps (if it has any) hold this device.
 */
class UpdateDeviceLocationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $device = $this->route('device');

        return $this->user() !== null && $device !== null
            && $this->user()->hasPermissionOnDevice('devices.location', $device);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ];
    }
}
