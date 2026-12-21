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
            // Message format (email only for now): null = the one-line message older versions send.
            'format' => ['sometimes', 'nullable', Rule::enum(MessageFormat::class)],
            'alert_template_id' => ['sometimes', 'nullable', 'integer', 'exists:alert_templates,id'],
            'message_options' => ['sometimes', 'nullable', 'array:short_max_length,empty_subject'],
            'message_options.short_max_length' => ['sometimes', 'nullable', 'integer', 'min:40', 'max:1000'],
            'message_options.empty_subject' => ['sometimes', 'boolean'],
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
