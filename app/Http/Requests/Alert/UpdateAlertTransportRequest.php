<?php

namespace App\Http\Requests\Alert;

use App\Enums\MessageFormat;
use App\Enums\TransportType;
use App\Rules\SafeOutboundUrl;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Update a transport. Config fields (email / webhook_url) are write-only:
 * a blank field keeps the existing encrypted value.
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
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'type' => ['sometimes', 'required', Rule::enum(TransportType::class)],
            'enabled' => ['sometimes', 'boolean'],
            // Message format (email, Teams and Discord have them): null = the one-line message.
            'format' => ['sometimes', 'nullable', Rule::enum(MessageFormat::class)],
            'alert_template_id' => ['sometimes', 'nullable', 'integer', 'exists:alert_templates,id'],
            'message_options' => ['sometimes', 'nullable', 'array:short_max_length,empty_subject,mention'],
            'message_options.short_max_length' => ['sometimes', 'nullable', 'integer', 'min:40', 'max:1000'],
            'message_options.empty_subject' => ['sometimes', 'boolean'],
            // Discord: who a new alert pings, `here` or a role's id.
            'message_options.mention' => ['sometimes', 'nullable', 'string', 'regex:/^(here|\d{15,22})$/'],
            'email' => ['nullable', 'email'],
            // SafeOutboundUrl - see StoreAlertTransportRequest.
            'webhook_url' => ['nullable', 'url', new SafeOutboundUrl],
            'telegram_token' => ['nullable', 'string', 'max:255'],
            'telegram_chat_id' => ['nullable', 'string', 'max:64'],
            'pagerduty_key' => ['nullable', 'string', 'max:255'],
            'nocgenie_token' => ['nullable', 'string', 'max:255'],
            'nocgenie_url' => ['nullable', 'url', new SafeOutboundUrl],
        ];
    }
}
