<?php

namespace App\Actions\Alerts\Messages;

use App\Enums\MessageFormat;

/**
 * Shapes a rendered alert for the Email transport, one way per format:
 *
 *  - short: the short line alone, cut to a length (default 160) for email-to-SMS gateways, with
 *    an optional empty subject (many gateways put the subject in front of the text);
 *  - plain: the subject, and the body as plain text with links written out;
 *  - rich: the body as HTML in a simple email layout, with the plain text as its second part.
 */
class EmailMessage
{
    public const SHORT_MAX_DEFAULT = 160;

    /** @param array<string, mixed> $options the transport's message_options */
    public function build(MessageFormat $format, RenderedMessage $message, array $options = [], bool $recovery = false): EmailContent
    {
        if ($format === MessageFormat::Short) {
            $max = self::shortMax($options);
            $subject = ($options['empty_subject'] ?? false) ? '' : $message->subject;

            return new EmailContent($subject, self::cut($message->short, $max));
        }

        $text = MarkdownOutput::text($message->markdown);
        $footer = 'Sent by My Mate · '.rtrim((string) config('app.url'), '/').'/alerts';
        $plain = ($text !== '' ? $text."\n\n" : '').'-- '."\n".$footer;

        if ($format === MessageFormat::Plain) {
            return new EmailContent($message->subject, $plain);
        }

        $html = view('mail.alert', [
            'subject' => $message->subject,
            'body' => MarkdownOutput::html($message->markdown),
            'recovery' => $recovery,
            'alertsUrl' => rtrim((string) config('app.url'), '/').'/alerts',
        ])->render();

        return new EmailContent($message->subject, $plain, $html);
    }

    /** @param array<string, mixed> $options */
    public static function shortMax(array $options): int
    {
        $max = $options['short_max_length'] ?? null;

        return is_int($max) && $max >= 40 && $max <= 1000 ? $max : self::SHORT_MAX_DEFAULT;
    }

    /** Cut to `$max` characters, ending in "..." when cut. ASCII dots: SMS gateways count "…" oddly. */
    public static function cut(string $text, int $max): string
    {
        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 3)).'...';
    }
}
