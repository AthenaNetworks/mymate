<?php

namespace App\Http\Requests\Alert;

use App\Enums\TransportType;
use App\Models\AlertTransport;
use App\Rules\SafeOutboundUrl;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Update a transport. Config fields (email / webhook_url / tokens) are write-only: a blank field
 * keeps the existing encrypted value, but only while the type stays the same and a value is
 * stored. Changing the type needs the new type's required fields, or the transport would save
 * fine and then fail every delivery (a Slack transport switched to NOCgenie has no token).
 */
class UpdateAlertTransportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'type' => ['sometimes', 'required', Rule::enum(TransportType::class)],
            'enabled' => ['sometimes', 'boolean'],
            'email' => ['nullable', 'email'],
            // SafeOutboundUrl - see StoreAlertTransportRequest.
            'webhook_url' => ['nullable', 'url', new SafeOutboundUrl],
            'telegram_token' => ['nullable', 'string', 'max:255'],
            'telegram_chat_id' => ['nullable', 'string', 'max:64'],
            'pagerduty_key' => ['nullable', 'string', 'max:255'],
            'nocgenie_token' => ['nullable', 'string', 'max:255'],
            'nocgenie_url' => ['nullable', 'url', new SafeOutboundUrl],
        ];

        /** @var AlertTransport $transport */
        $transport = $this->route('alert_transport');
        $type = $this->has('type') ? TransportType::tryFrom((string) $this->input('type')) : $transport->type;
        if ($type === null) {
            return $rules; // an unknown type fails its own rule
        }
        // A full save (the form always sends the type) must leave a working config; a partial
        // update that only renames or toggles a transport doesn't touch it, so isn't held up.
        $changed = $type !== $transport->type;
        $stored = $transport->config ?? [];
        foreach ($type->requiredConfig() as $field) {
            if ($changed || ($this->has('type') && blank($stored[$field] ?? null))) {
                $rules[$field][] = 'required';
            }
        }

        return $rules;
    }
}
