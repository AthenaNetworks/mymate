<?php

namespace App\Http\Controllers\Api;

use App\Actions\Alerts\SendAlert;
use App\Actions\Alerts\TransportRejected;
use App\Enums\MessageFormat;
use App\Enums\TransportType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Alert\StoreAlertTransportRequest;
use App\Http\Requests\Alert\UpdateAlertTransportRequest;
use App\Http\Resources\AlertTransportResource;
use App\Models\AlertTransport;
use App\Support\KeptSecret;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Alert transport CRUD. The config (email / webhook URL) is encrypted
 * + never returned; write-only on update (blank keeps the existing value).
 */
class AlertTransportController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return AlertTransportResource::collection(AlertTransport::orderBy('name')->get());
    }

    public function store(StoreAlertTransportRequest $request): JsonResponse
    {
        $data = $request->validated();
        $transport = AlertTransport::create([
            'name' => $data['name'],
            'type' => $data['type'],
            'enabled' => $data['enabled'] ?? true,
            'config' => $this->configFrom($data),
        ] + $this->messageFrom($data, $data['type']));

        return (new AlertTransportResource($transport))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateAlertTransportRequest $request, AlertTransport $alertTransport): AlertTransportResource
    {
        $data = $request->validated();
        $attrs = [];
        if (isset($data['name'])) {
            $attrs['name'] = $data['name'];
        }
        if (isset($data['type'])) {
            $attrs['type'] = $data['type'];
        }
        if (array_key_exists('enabled', $data)) {
            $attrs['enabled'] = $data['enabled'];
        }
        $attrs += $this->messageFrom($data, $data['type'] ?? $alertTransport->type->value, $alertTransport);
        // Rebuild config only if a secret/address was supplied (blank = keep existing).
        if (! empty($data['email'])) {
            $attrs['config'] = ['email' => $data['email']];
        } elseif (! empty($data['webhook_url'])) {
            $attrs['config'] = ['webhook_url' => $data['webhook_url']];
        } elseif (! empty($data['telegram_token']) || ! empty($data['telegram_chat_id'])) {
            $attrs['config'] = ['telegram_token' => $data['telegram_token'] ?? null, 'telegram_chat_id' => $data['telegram_chat_id'] ?? null];
        } elseif (! empty($data['pagerduty_key'])) {
            $attrs['config'] = ['pagerduty_key' => $data['pagerduty_key']];
        } elseif (! empty($data['nocgenie_token']) || ! empty($data['nocgenie_url'])) {
            // Two fields, so a new token alone keeps the stored URL, and a new URL keeps the
            // stored token (setting https://app.nocgenie.com goes back to the hosted service) -
            // but only on the same host: the token is sent to whatever the URL names, so it
            // must not follow the URL somewhere else (see KeptSecret).
            $old = $alertTransport->config ?? [];
            $url = ($data['nocgenie_url'] ?? null) ?: ($old['nocgenie_url'] ?? null);
            if (KeptSecret::wouldMove(
                ! empty($old['nocgenie_token']),
                $data['nocgenie_token'] ?? null,
                KeptSecret::origin(($old['nocgenie_url'] ?? null) ?: SendAlert::NOCGENIE_URL),
                KeptSecret::origin($url ?: SendAlert::NOCGENIE_URL),
            )) {
                throw ValidationException::withMessages(['nocgenie_token' => KeptSecret::message('integration token', 'NOCgenie stays at the same address')]);
            }
            $attrs['config'] = [
                'nocgenie_token' => ($data['nocgenie_token'] ?? null) ?: ($old['nocgenie_token'] ?? null),
                'nocgenie_url' => $url,
            ];
        }
        $alertTransport->update($attrs);

        return new AlertTransportResource($alertTransport);
    }

    public function destroy(AlertTransport $alertTransport): Response
    {
        $alertTransport->delete();

        return response()->noContent();
    }

    /** Send a test message through this transport (rate-limited at the route). */
    public function test(AlertTransport $transport, SendAlert $sender): JsonResponse
    {
        try {
            $sender->sendTest($transport);

            return response()->json(['ok' => true]);
        } catch (TransportRejected $e) {
            // Our own wording (a rejected token, a lapsed account) - safe to show, and it says what to fix.
            return response()->json(['ok' => false, 'error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (\Throwable) {
            return response()->json(['ok' => false, 'error' => 'Delivery failed.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /**
     * The message format fields that were sent. Only email, Teams and Discord have formats, so another type
     * keeps none, and a transport changed from one type to another drops the old one's.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function messageFrom(array $data, string $type, ?AlertTransport $current = null): array
    {
        $formats = array_map(fn (MessageFormat $f) => $f->value, MessageFormat::for(TransportType::from($type)));
        if ($formats === []) {
            return $current === null || $current->format !== null || $current->alert_template_id !== null
                ? ['format' => null, 'alert_template_id' => null, 'message_options' => null]
                : [];
        }
        $out = [];
        if (isset($data['format']) && ! in_array($data['format'], $formats, true)) {
            throw ValidationException::withMessages(['format' => 'This type of transport has no such format.']);
        }
        if ($current?->format !== null && ! in_array($current->format->value, $formats, true)) {
            $out = ['format' => null, 'message_options' => null];
        }
        foreach (['format', 'alert_template_id'] as $key) {
            if (array_key_exists($key, $data)) {
                $out[$key] = $data[$key];
            }
        }
        if (array_key_exists('message_options', $data)) {
            $options = array_filter($data['message_options'] ?? [], fn ($v) => $v !== null);
            $out['message_options'] = $options !== [] ? $options : null;
        }

        return $out;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function configFrom(array $data): array
    {
        return match ($data['type'] ?? null) {
            'email' => ['email' => $data['email'] ?? null],
            'telegram' => ['telegram_token' => $data['telegram_token'] ?? null, 'telegram_chat_id' => $data['telegram_chat_id'] ?? null],
            'pagerduty' => ['pagerduty_key' => $data['pagerduty_key'] ?? null],
            'nocgenie' => ['nocgenie_token' => $data['nocgenie_token'] ?? null, 'nocgenie_url' => ($data['nocgenie_url'] ?? null) ?: null],
            // slack / teams / messenger / webhook / discord
            default => ['webhook_url' => $data['webhook_url'] ?? null],
        };
    }
}
