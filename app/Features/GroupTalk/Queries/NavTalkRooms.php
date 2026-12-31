<?php

namespace App\Features\GroupTalk\Queries;

use App\Features\GroupTalk\TalkNotifyLevel;
use App\Files\FileOwners;
use App\Models\Group;
use App\Models\Member;

/**
 * No preview is drawn, so the leading message and its author are never hydrated — which is what
 * makes this affordable on a prop every page evaluates.
 */
class NavTalkRooms
{
    public const LIMIT = 10;

    public function __construct(private readonly JoinedTalkRooms $rooms) {}

    /**
     * @return array{rooms: list<array{id: int, name: string, imageUrl: string|null, color: string|null, unread: int, muted: bool}>, hasMore: bool}
     */
    public function __invoke(Member $viewer, int $limit = self::LIMIT): array
    {
        $rows = $this->rooms->ordered($viewer)->limit($limit + 1)->get();
        $shown = $rows->take($limit);
        $unread = $this->rooms->unread($viewer, $shown);

        return [
            'rooms' => $shown->map(function (Group $group) use ($unread): array {
                // The row in hand is the one FilePolicy would otherwise read again to sign the image's URL.
                if ($group->image !== null) {
                    app(FileOwners::class)->note($group);
                }

                return [
                    'id' => $group->getKey(),
                    'name' => $group->name,
                    // A sidebar row paints its image at 24px, so 48 is the whitelisted size that covers it at 2x.
                    'imageUrl' => $group->image?->thumbnailUrl(48, 48, square: true),
                    'color' => $group->color?->value,
                    'unread' => $unread[$group->getKey()]['count'] ?? 0,
                    'muted' => (bool) TalkNotifyLevel::tryFrom((string) $group->talk_notify_level)?->isQuiet(),
                ];
            })->values()->all(),
            'hasMore' => $rows->count() > $limit,
        ];
    }
}
