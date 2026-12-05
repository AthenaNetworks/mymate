<?php

namespace App\Http\Requests\Setting;

use App\Rules\SafeOutboundHost;
use App\Support\KeptSecret;
use App\Support\MailSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Operator SMTP mail-server config. Password is write-only (blank = keep, while it would
 * still go to the same server and account).
 */
class UpdateMailSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null; // authenticated operators only
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // SafeOutboundHost blocks loopback/link-local/reserved
            // targets but allows RFC1918 - an internal SMTP relay is a legitimate target.
            'host' => ['required', 'string', 'max:255', new SafeOutboundHost],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'encryption' => ['required', Rule::in(MailSettings::ENCRYPTIONS)],
            'username' => ['nullable', 'string', 'max:255'],
            // Blank/omitted keeps the stored password; a value replaces it (encrypted on save).
            'password' => ['nullable', 'string', 'max:1024'],
            'from_address' => ['required', 'email', 'max:255'],
            'from_name' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * A blank password keeps the stored one - but only for the server and account it was
     * entered for ({@see KeptSecret}). Encryption counts too: turning it off would put the
     * password on the wire in the clear.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['host', 'port', 'encryption', 'username'])) {
                return;
            }
            $now = app(MailSettings::class)->publicView();
            if (KeptSecret::wouldMove(
                $now['password_set'],
                $this->input('password'),
                [KeptSecret::host($now['host']), (int) $now['port'], $now['encryption'], $now['username']],
                [KeptSecret::host($this->input('host')), (int) $this->input('port'), $this->input('encryption'), $this->input('username')],
            )) {
                $validator->errors()->add('password', KeptSecret::message('password', 'the server, port, encryption and username stay the same'));
            }
        }];
    }
}
