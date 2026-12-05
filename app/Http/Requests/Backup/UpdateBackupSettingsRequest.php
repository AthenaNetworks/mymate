<?php

namespace App\Http\Requests\Backup;

use App\Rules\SidecarUrl;
use App\Support\BackupSettings;
use App\Support\KeptSecret;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Rusted backup-engine connection config. Admin-only (enforced by the
 * `RestrictWritesToAdmins` middleware on the route group). The token, SSH password and
 * enable password are write-only (blank/omitted = keep the stored one), and the token is only
 * kept while the URL still points at the same host and port.
 *
 * The `api_url` is deliberately NOT run through SafeOutboundHost/OutboundHostGuard: unlike
 * an operator-supplied alert webhook, this is trusted admin-only infrastructure that points
 * at loopback by design - the SSRF guard would reject the correct default. It does have to be
 * an address and nothing else (no query string, fragment or credentials) and not a link-local
 * or cloud metadata one ({@see SidecarUrl}).
 */
class UpdateBackupSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'api_url' => ['required', 'string', 'max:255', 'url:http,https', new SidecarUrl],
            'timeout' => ['nullable', 'integer', 'min:5', 'max:600'],
            // Write-only secret - blank/omitted keeps the stored token.
            'api_token' => ['nullable', 'string', 'max:1024'],
            // Optional default SSH login used for devices whose own credential can't be reused.
            'ssh_username' => ['nullable', 'string', 'max:255'],
            'ssh_password' => ['nullable', 'string', 'max:1024'],
            'ssh_enable' => ['nullable', 'string', 'max:1024'],
        ];
    }

    /**
     * A blank token keeps the one in use - but only for the address it was entered for
     * ({@see KeptSecret}). That covers a token that comes from the environment too: it was
     * provisioned for the engine at the configured URL, not for wherever the form now points.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->has('api_url')) {
                return;
            }
            $settings = app(BackupSettings::class);
            if (KeptSecret::wouldMove(
                $settings->apiToken() !== '',
                $this->input('api_token'),
                KeptSecret::origin($settings->apiUrl()),
                KeptSecret::origin((string) $this->input('api_url')),
            )) {
                $validator->errors()->add('api_token', KeptSecret::message('API token', 'the backup engine stays at the same address'));
            }
        }];
    }
}
