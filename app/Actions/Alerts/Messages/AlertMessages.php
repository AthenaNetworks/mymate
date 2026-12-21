<?php

namespace App\Actions\Alerts\Messages;

use App\Enums\AlertCondition;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;

/**
 * Formatted alert messages for transports that have a message format: builds the alert's
 * context, renders the transport's template (or the built-in one) and shapes the result for the
 * transport. Only email has formats on this branch; a chat transport's adapter would sit beside
 * {@see EmailMessage} and reuse the context and the renderer.
 */
class AlertMessages
{
    public function __construct(
        private AlertContext $contexts,
        private TemplateRenderer $renderer,
        private EmailMessage $email,
    ) {}

    /** @return array<string, mixed> */
    public function context(AlertPolicy $policy, AlertEvent $event, bool $recovery): array
    {
        return $this->contexts->forEvent($policy, $event, $recovery);
    }

    /** @param array<string, mixed> $context */
    public function email(AlertTransport $transport, array $context, bool $recovery): EmailContent
    {
        $rendered = $this->renderer->render(
            $transport->template?->content,
            $context['alert']['kind'] ?? null,
            $recovery,
            $context,
        );

        return $this->email->build($transport->format, $rendered, $transport->message_options ?? [], $recovery, $context);
    }

    /** What a formatted transport's Test button sends: the sample device-down alert. */
    public function testEmail(AlertTransport $transport): EmailContent
    {
        $content = $this->email($transport, $this->contexts->sample(AlertCondition::DeviceDown, false), false);

        // An SMS gateway mail may have no subject; mark the text instead then.
        return $content->subject !== ''
            ? new EmailContent('[TEST] '.$content->subject, $content->text, $content->html, $content->images)
            : new EmailContent('', EmailMessage::cut('[TEST] '.$content->text, EmailMessage::shortMax($transport->message_options ?? [])));
    }
}
