<?php

namespace App\Actions\Alerts\Messages;

use App\Actions\Alerts\Graphs\AlertGraphs;
use App\Actions\Alerts\Graphs\Graph;
use App\Enums\MessageFormat;

/**
 * Shapes a rendered alert for the Email transport, one way per format:
 *
 *  - short: the short line alone, cut to a length (default 160) for email-to-SMS gateways, with
 *    an optional empty subject (many gateways put the subject in front of the text);
 *  - plain: the subject, and the body as plain text with links written out;
 *  - rich: the body as HTML in a simple email layout, with the plain text as its second part.
 *
 * Graphs are pictures inside the rich email (nothing to load from the server, which a mail client
 * may not reach), and links in the text.
 */
class EmailMessage
{
    public const SHORT_MAX_DEFAULT = 160;

    public function __construct(private AlertGraphs $graphs) {}

    /**
     * @param  array<string, mixed>  $options  the transport's message_options
     * @param  array<string, mixed>  $context  the alert's template context, for its graphs
     */
    public function build(MessageFormat $format, RenderedMessage $message, array $options = [], bool $recovery = false, array $context = []): EmailContent
    {
        if ($format === MessageFormat::Short) {
            $max = self::shortMax($options);
            $subject = ($options['empty_subject'] ?? false) ? '' : $message->subject;

            return new EmailContent($subject, self::cut($message->short, $max));
        }

        $graphs = $this->graphs->in($message->markdown, $context, $format === MessageFormat::Rich);
        $text = MarkdownOutput::text(AlertGraphs::place($message->markdown, $graphs, AlertGraphs::link(...)));
        $footer = 'Sent by My Mate · '.rtrim((string) config('app.url'), '/').'/alerts';
        $plain = ($text !== '' ? $text."\n\n" : '').'-- '."\n".$footer;

        if ($format === MessageFormat::Plain) {
            return new EmailContent($message->subject, $plain);
        }

        $images = [];
        $body = MarkdownOutput::html(AlertGraphs::place($message->markdown, $graphs, function (Graph $g) use (&$images): string {
            if ($g->png === null) {
                return AlertGraphs::link($g);
            }
            $cid = 'graph-'.(count($images) + 1).'@mymate';
            $images[] = ['cid' => $cid, 'name' => "{$g->name}.png", 'png' => $g->png];

            return AlertGraphs::picture($g, "cid:{$cid}");
        }));
        // Outlook goes by the width attribute, everything else by the style.
        $body = str_replace('<img src="cid:graph-', '<img width="550" style="display:block; width:100%; max-width:550px; height:auto; border:0;" src="cid:graph-', $body);

        $html = view('mail.alert', [
            'subject' => $message->subject,
            'body' => $body,
            'recovery' => $recovery,
            'update' => $context['alert']['update'] ?? false,
            'alertsUrl' => rtrim((string) config('app.url'), '/').'/alerts',
        ])->render();

        return new EmailContent($message->subject, $plain, $html, $images);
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
