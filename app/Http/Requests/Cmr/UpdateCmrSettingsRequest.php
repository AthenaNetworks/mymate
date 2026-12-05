<?php

namespace App\Http\Requests\Cmr;

use App\Rules\SidecarUrl;
use App\Support\CmrSettings;
use App\Support\KeptSecret;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * CMR controller connection config. Admin-only (route middleware). The token is write-only
 * (blank/omitted = keep, while the URL still points at the same host and port). As with the
 * Rusted URL, the API URL is loopback infra, so it isn't run through the SSRF guard - but it
 * has to be an address and nothing else, and not a link-local or cloud metadata one
 * ({@see SidecarUrl}).
 */
class UpdateCmrSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
            'api_url' => ['required', 'string', 'max:255', 'url:http,https', new SidecarUrl],
            'api_token' => ['nullable', 'string', 'max:1024'],
            // What devices are told to connect to: a host name or an IP, no scheme or port.
            'public_host' => ['nullable', 'string', 'max:253', 'regex:/^[A-Za-z0-9.:\-\[\]]+$/'],
        ];
    }

    /**
     * A blank token keeps the one in use (stored, or from the environment) - but only for the
     * address it was entered for ({@see KeptSecret}).
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->has('api_url')) {
                return;
            }
            $settings = app(CmrSettings::class);
            if (KeptSecret::wouldMove(
                $settings->apiToken() !== '',
                $this->input('api_token'),
                KeptSecret::origin($settings->apiUrl()),
                KeptSecret::origin((string) $this->input('api_url')),
            )) {
                $validator->errors()->add('api_token', KeptSecret::message('API token', 'the CMR controller stays at the same address'));
            }
        }];
    }
}
