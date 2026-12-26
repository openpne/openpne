<?php

declare(strict_types=1);

namespace App\Features\TalkImport;

enum ImportSource: string
{
    case Line = 'line';
    case Slack = 'slack';
    case Discord = 'discord';
    case WhatsApp = 'whatsapp';
    case Table = 'table';

    public function label(): string
    {
        return match ($this) {
            self::Line => 'LINE',
            self::Slack => 'Slack',
            self::Discord => 'Discord',
            self::WhatsApp => 'WhatsApp',
            self::Table => 'CSV',
        };
    }

    /**
     * Where this service keeps the files its export only links to. Nothing else is fetched on an import's word.
     *
     * @return list<string>
     */
    public function fileHosts(): array
    {
        return match ($this) {
            self::Slack => ['files.slack.com'],
            self::Discord => ['cdn.discordapp.com', 'media.discordapp.net'],
            default => [],
        };
    }

    /** The one form a service's own key is stored in. */
    public static function origin(string $key): string
    {
        return hash('sha256', $key);
    }
}
