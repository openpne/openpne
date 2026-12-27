<?php

declare(strict_types=1);

namespace App\Features\Stickers;

use App\Features\Group\GroupMembership;
use App\Models\Group;
use App\Models\Member;
use App\Services\SnsSettingService;
use App\Support\Feature;
use App\Support\SnsSettingKey;

/** Words sent as a picture: the message keeps the words as its body, and the look beside them (docs/internals/stickers.md). */
final class WordSticker
{
    /** Code points; longer words come out too small to read as a sticker. */
    public const MAX_LENGTH = 12;

    /** How many words a site may offer. */
    public const MAX_WORDS = 20;

    /**
     * The look to store with a new message, or null for one sent as plain words. A look that cannot be used
     * is dropped rather than refused: a tab opened before a setting changed still gets its words through.
     */
    public static function lookFor(string $body, mixed $look, bool $hasAttachments): ?StickerLook
    {
        if (! is_string($look) || $hasAttachments || ! self::fits($body) || ! Feature::Stickers->enabled()) {
            return null;
        }

        return in_array($look, app(SnsSettingService::class)->get(SnsSettingKey::StickerLooks), true) ? StickerLook::tryFrom($look) : null;
    }

    public static function fits(string $words): bool
    {
        return mb_trim($words) !== '' && mb_strlen($words) <= self::MAX_LENGTH && ! str_contains($words, "\n");
    }

    /**
     * What a composer or a comment form offers, words and pictures; null while the unit is off. `$group` is the
     * one it writes in, and `$manageUrl` where the sender may register that group's pictures.
     *
     * @return array{words: list<string>, looks: list<string>, maxLength: int, pictures: array{site: list<array{id: int, name: string, imageUrl: string}>, group: list<array{id: int, name: string, imageUrl: string}>}, manageUrl: string|null}|null
     */
    public static function offered(?Group $group = null, ?string $manageUrl = null): ?array
    {
        if (! Feature::Stickers->enabled()) {
            return null;
        }
        $settings = app(SnsSettingService::class);

        return [
            'words' => self::lines($settings->get(SnsSettingKey::StickerWords)),
            'looks' => $settings->get(SnsSettingKey::StickerLooks),
            'maxLength' => self::MAX_LENGTH,
            'pictures' => PictureSticker::offered($group),
            'manageUrl' => $manageUrl,
        ];
    }

    /**
     * What is offered to a member who writes in a group, on its board or in its talk.
     *
     * @return array{words: list<string>, looks: list<string>, maxLength: int, pictures: array{site: list<array{id: int, name: string, imageUrl: string}>, group: list<array{id: int, name: string, imageUrl: string}>}, manageUrl: string|null}|null
     */
    public static function offeredIn(Group $group, Member $viewer): ?array
    {
        return self::offered($group, GroupMembership::canManage($group, $viewer) ? route('group.stickers.index', $group, absolute: false) : null);
    }

    /**
     * One word a line, as an administrator writes them.
     *
     * @return list<string>
     */
    public static function lines(string $words): array
    {
        // Not trim(), which leaves the full-width space a Japanese input method types.
        $lines = array_map(mb_trim(...), preg_split('/\R/u', $words) ?: []);

        return array_values(array_unique(array_filter($lines, static fn (string $line): bool => $line !== '')));
    }

    /** The words a site offers until an administrator writes its own. */
    public static function shippedWords(): string
    {
        return implode("\n", str_starts_with(app()->getLocale(), 'ja')
            ? ['了解です', 'ありがとう', 'よろしく', 'おつかれさま', 'いいね', 'おめでとう', 'ごめんなさい']
            : ['Got it', 'Thanks', 'Please', 'Good work', 'Nice', 'Congrats', 'Sorry']);
    }
}
