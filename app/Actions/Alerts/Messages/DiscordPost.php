<?php

namespace App\Actions\Alerts\Messages;

/** One Discord webhook message: its JSON, and the pictures uploaded with it. */
final readonly class DiscordPost
{
    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $files  PNG data by the file name an embed's attachment:// uses
     */
    public function __construct(public array $body, public array $files = []) {}
}
