<?php

namespace App\Enums;

/**
 * How an alert is delivered. Email via Laravel Mail; Slack / Teams / Messenger / a generic
 * Webhook via an incoming-webhook POST of `{"text": ...}`; Discord via `{"content": ...}`;
 * Telegram via the Bot API (bot token + chat id); PagerDuty via its Events API (routing key);
 * NOCgenie via its inbound API (integration token, optional self-hosted URL).
 * Transport config (address / URL / tokens) is encrypted at rest and never returned.
 */
enum TransportType: string
{
    case Email = 'email';
    case Slack = 'slack';
    case Teams = 'teams';
    case Messenger = 'messenger';
    case Webhook = 'webhook';
    case Discord = 'discord';
    case Telegram = 'telegram';
    case Pagerduty = 'pagerduty';
    case Nocgenie = 'nocgenie';

    /**
     * The config fields this type can't deliver without (nocgenie_url is optional).
     *
     * @return list<string>
     */
    public function requiredConfig(): array
    {
        return match ($this) {
            self::Email => ['email'],
            self::Telegram => ['telegram_token', 'telegram_chat_id'],
            self::Pagerduty => ['pagerduty_key'],
            self::Nocgenie => ['nocgenie_token'],
            self::Slack, self::Teams, self::Messenger, self::Webhook, self::Discord => ['webhook_url'],
        };
    }
}
