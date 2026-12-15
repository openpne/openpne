<?php

declare(strict_types=1);

namespace App\LinkCard;

use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;

/**
 * Every reader of the switch has to agree or it does not mean what it says (docs/internals/link-cards.md,
 * "The setting"). Read through one method so a later change cannot reach only some of them.
 */
final class LinkCardSettings
{
    private ?bool $enabled = null;

    private ?bool $youtubeEmbedEnabled = null;

    public function __construct(private readonly SnsSettingService $settings) {}

    /**
     * Remembered for as long as this instance lives, which the container makes one request or one
     * queued job (AppServiceProvider binds it scoped). The setting is stored behind a cache the
     * default store keeps in the database, so a fresh read costs a query — and a page of talk asks
     * once per message, twice over.
     */
    public function enabled(): bool
    {
        return $this->enabled ??= (bool) $this->settings->get(SnsSettingKey::LinkCardEnabled);
    }

    public function youtubeEmbedEnabled(): bool
    {
        return $this->youtubeEmbedEnabled ??= (bool) $this->settings->get(SnsSettingKey::YoutubeEmbedEnabled);
    }
}
