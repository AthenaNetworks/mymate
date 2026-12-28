<?php

namespace App\Http\Controllers\Api;

use App\Actions\Alerts\Graphs\AlertGraphs;
use App\Actions\Alerts\Messages\AlertContext;
use App\Actions\Alerts\Messages\BuiltinTemplate;
use App\Actions\Alerts\Messages\DiscordMessage;
use App\Actions\Alerts\Messages\EmailContent;
use App\Actions\Alerts\Messages\EmailMessage;
use App\Actions\Alerts\Messages\TeamsCard;
use App\Actions\Alerts\Messages\TemplateContent;
use App\Actions\Alerts\Messages\TemplateRenderer;
use App\Enums\AlertCondition;
use App\Enums\MessageFormat;
use App\Enums\TransportType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Alert\AlertTemplateRequest;
use App\Http\Resources\AlertTemplateResource;
use App\Models\AlertTemplate;
use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Message templates for formatted alert transports (the Alerts page's Templates tab), and a
 * preview that renders one against sample data, or a real device, without saving it. Writes
 * (the preview is a POST too) are admin-only through RestrictWritesToAdmins.
 */
class AlertTemplateController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'data' => AlertTemplateResource::collection(AlertTemplate::withCount('transports')->orderBy('name')->get()),
            // The template a formatted transport uses until it picks one; read-only.
            'builtin' => ['name' => BuiltinTemplate::NAME, 'content' => BuiltinTemplate::content()],
        ]);
    }

    public function store(AlertTemplateRequest $request): JsonResponse
    {
        $template = AlertTemplate::create($request->templateAttributes());

        return (new AlertTemplateResource($template->loadCount('transports')))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(AlertTemplateRequest $request, AlertTemplate $alertTemplate): AlertTemplateResource
    {
        $alertTemplate->update($request->templateAttributes());

        return new AlertTemplateResource($alertTemplate->loadCount('transports'));
    }

    /** Transports that used it go back to the built-in template (the key is nulled on delete). */
    public function destroy(AlertTemplate $alertTemplate): Response
    {
        $alertTemplate->delete();

        return response()->noContent();
    }

    /**
     * Render a template (unsaved; the built-in one when `content` is left out) for one alert kind,
     * firing or resolved, in one format. Answers what would be sent, plus syntax errors and
     * warnings (unknown variables or filters) for the editor.
     */
    public function preview(Request $request, TemplateRenderer $renderer, AlertContext $contexts, EmailMessage $email, TeamsCard $teams, DiscordMessage $discord, AlertGraphs $graphs): JsonResponse
    {
        $data = $request->validate([
            'content' => ['nullable', 'array'],
            'condition' => ['nullable', Rule::enum(AlertCondition::class)],
            'recovery' => ['sometimes', 'boolean'],
            'format' => ['sometimes', Rule::enum(MessageFormat::class)],
            // Whose card: Teams and Discord have formats of the same name.
            'transport' => ['sometimes', Rule::in(['teams', 'discord'])],
            'device_id' => ['nullable', 'integer', 'exists:devices,id'],
            'short_max_length' => ['nullable', 'integer', 'min:40', 'max:1000'],
        ]);
        $condition = isset($data['condition']) ? AlertCondition::from($data['condition']) : AlertCondition::DeviceDown;
        $recovery = (bool) ($data['recovery'] ?? false);
        $format = MessageFormat::tryFrom($data['format'] ?? '') ?? MessageFormat::Rich;
        $device = isset($data['device_id']) ? Device::find($data['device_id']) : null;
        $content = isset($data['content']) ? TemplateContent::normalise($data['content']) : BuiltinTemplate::content();

        $check = $renderer->check($content, fn ($c, $r) => $contexts->sample($c, $r, $device));
        $context = $contexts->sample($condition, $recovery, $device);
        $rendered = $renderer->render($content, $condition->value, $recovery, $context);
        $options = isset($data['short_max_length']) ? ['short_max_length' => $data['short_max_length']] : [];
        $isCard = in_array($format, MessageFormat::for(TransportType::Teams), true);
        $post = $isCard && ($data['transport'] ?? null) === 'discord' ? $discord->build($format, $rendered, $context, $recovery) : null;
        $card = $isCard && $post === null ? $teams->build($format, $rendered, $context, $recovery) : null;
        $out = match (true) {
            $post !== null => new EmailContent($rendered->subject, $rendered->subject, view('mail.discord-preview', ['post' => $post])->render()),
            $card !== null => new EmailContent($rendered->subject, $rendered->subject, view('mail.teams-preview', ['card' => $card['attachments'][0]['content']])->render()),
            default => $email->build($format, $rendered, $options, $recovery, $context),
        };
        // The preview has no attachments, so its pictures go inside the HTML.
        $html = $out->html;
        foreach ($out->images as $image) {
            $html = str_replace("cid:{$image['cid']}", 'data:image/png;base64,'.base64_encode($image['png']), (string) $html);
        }

        return response()->json(['data' => [
            'subject' => $out->subject,
            'text' => $out->text,
            'html' => $html,
            'bytes' => $card !== null ? TeamsCard::bytes($card) : null,
            'characters' => $post !== null ? DiscordMessage::characters($post->body) : null,
            'graphs_available' => $graphs->available(),
            'short' => EmailMessage::cut($rendered->short, EmailMessage::shortMax($options)),
            'short_length' => mb_strlen($rendered->short),
            'version' => TemplateContent::pick($content, $condition->value, $recovery)['version'],
            'fallback' => $rendered->fallback,
            'errors' => $check['errors'],
            'warnings' => $check['warnings'],
        ]]);
    }
}
