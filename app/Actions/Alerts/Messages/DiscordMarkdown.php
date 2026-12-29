<?php

namespace App\Actions\Alerts\Messages;

/**
 * A rendered template body as the same elements a Teams card gets ({@see CardMarkdown}), with the
 * text in Discord's Markdown. {@see DiscordMessage} lays them out in embeds.
 */
final class DiscordMarkdown extends CardMarkdown
{
    protected const BREAK = "\n";

    /** Also stops spoilers (||), and mentions, channels and timestamps (<...>). */
    public static function escape(string $text): string
    {
        return (string) preg_replace('/[<|]/', '\\\\$0', parent::escape($text));
    }

    protected static function code(string $text): string
    {
        return "```\n".str_replace('```', "`\u{200b}``", $text)."\n```";
    }

    /** Pictures are uploaded beside the message, not put inside it. */
    protected static function picture(string $id, string $png): string
    {
        return "attachment://{$id}.png";
    }
}
