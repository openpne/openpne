<?php

namespace App\Features\Profile\Serializers;

use App\Features\AiAccount\OwnerDisclosure;
use App\Features\Diary\Queries\RecentMemberDiaries;
use App\Features\Diary\Serializers\DiarySerializer;
use App\Features\Friend\Queries\ListFriends;
use App\Features\Group\Queries\ListMemberGroups;
use App\Features\Home\Serializers\PageSections;
use App\Features\Profile\Data\ProfileFieldValue;
use App\Features\Timeline\Queries\MemberTimeline;
use App\Files\CoverRungs;
use App\Models\Member;
use App\Support\Feature;
use Illuminate\Support\Collection;

/**
 * A source that varies by viewer takes both viewer and owner, so the owner's rows resolve at the
 * viewer's clearance. The page-level gates and the fields' own visibility are the controller's,
 * already applied.
 */
final class MemberPageSerializer
{
    private const DIARY_ROWS = 3;

    /** Group cards: two full rows of three. */
    private const GROUPS = 6;

    /** Faces in the people grid: the seat map's two rows, four and five. */
    private const FRIENDS = 9;

    /**
     * @param  Collection<int, ProfileFieldValue>  $fields  already resolved at the viewer's clearance
     * @param  'friend'|'sent'|'received'|'none'|null  $friendStatus  null = self, an AI account without a request, or no entry to offer
     * @param  string|null  $adminUrl  null unless the viewer may open the admin panel
     * @return array{profile: array{id: int, name: string, coverUrl: string|null, coverUrlLarge: string|null, avatarUrl: string|null, avatarUrlLarge: string|null, avatarColor: string|null, isAi: bool, aiOwner: array{id: int, name: string}|null, bio: string|null, age: int|null, isSelf: bool, friendStatus: string|null, adminUrl: string|null}, fields: list<array{name: string, caption: string, value: string}>, groups: list<array{id: int, name: string, imageUrl: string|null, href: string}>, friends: list<array{id: int, name: string, imageUrl: string|null, avatarColor: string|null, isAi: bool, href: string}>, recentPhotos: list<array{source: 'diary'|'timeline', href: string, at: string, image: array}>, recentDiaries: list<array>}
     */
    public static function page(
        Member $viewer,
        Member $owner,
        Collection $fields,
        bool $isSelf,
        string $lang,
        ?int $age,
        ?string $friendStatus,
        ?string $adminUrl,
    ): array {
        // The same rows feed both halves of the "latest" section: the newest few as list rows, all of
        // them as picture sources.
        $diaries = Feature::Diary->enabled()
            ? (new RecentMemberDiaries)($viewer, $owner, PageSections::PHOTOS)->load('images.file')
            : collect();

        return [
            'profile' => self::profile($viewer, $owner, $fields, $lang, $isSelf, $age, $friendStatus, $adminUrl),
            'fields' => ProfileSerializer::fieldRows($fields, $lang),
            // A joined group is public to anyone who may open the page, so this takes no viewer.
            'groups' => PageSections::groups(Feature::Group->enabled()
                ? (new ListMemberGroups)->take($owner, self::GROUPS)
                : collect()),
            'friends' => PageSections::people(Feature::Friend->enabled()
                ? (new ListFriends)->take($viewer, $owner, self::FRIENDS)
                : collect()),
            'recentPhotos' => PageSections::photos($diaries, Feature::Timeline->enabled()
                ? (new MemberTimeline)->take($viewer, $owner, PageSections::PHOTOS)
                : collect()),
            'recentDiaries' => $diaries->take(self::DIARY_ROWS)->map([DiarySerializer::class, 'summary'])->values()->all(),
        ];
    }

    /**
     * A guest gets the heading and the fields alone: every list is empty whatever its rows' own
     * visibility.
     *
     * @param  Collection<int, ProfileFieldValue>  $fields  already resolved at a guest's clearance
     * @return array{profile: array<string, mixed>, fields: list<array{name: string, caption: string, value: string}>, groups: array{}, friends: array{}, recentPhotos: array{}, recentDiaries: array{}}
     */
    public static function guestPage(Member $owner, Collection $fields, string $lang, ?int $age): array
    {
        return [
            'profile' => self::profile(null, $owner, $fields, $lang, isSelf: false, age: $age, friendStatus: null, adminUrl: null),
            'fields' => ProfileSerializer::fieldRows($fields, $lang),
            'groups' => [],
            'friends' => [],
            'recentPhotos' => [],
            'recentDiaries' => [],
        ];
    }

    /**
     * A guest gets the 180px avatar alone and no header image (docs/internals/member-profile.md, "Profile page audience").
     *
     * @param  Collection<int, ProfileFieldValue>  $fields
     * @return array{id: int, name: string, coverUrl: string|null, coverUrlLarge: string|null, avatarUrl: string|null, avatarUrlLarge: string|null, avatarColor: string|null, isAi: bool, aiOwner: array{id: int, name: string}|null, bio: string|null, age: int|null, isSelf: bool, friendStatus: string|null, adminUrl: string|null}
     */
    private static function profile(
        ?Member $viewer,
        Member $owner,
        Collection $fields,
        string $lang,
        bool $isSelf,
        ?int $age,
        ?string $friendStatus,
        ?string $adminUrl,
    ): array {
        $guest = $viewer === null;
        $file = $owner->avatar?->file;
        $aiOwner = OwnerDisclosure::ownerFor($viewer, $owner);

        return [
            'id' => $owner->getKey(),
            'name' => $owner->name,
            ...CoverRungs::of($guest ? null : $owner->cover?->file),
            'avatarUrl' => $file?->thumbnailUrl(180, 180, square: true),
            'avatarUrlLarge' => $guest ? null : $file?->thumbnailUrl(320, 320, square: true),
            'avatarColor' => $owner->avatar_color?->hex(),
            'isAi' => $owner->isAiAccount(),
            'aiOwner' => $aiOwner === null ? null : ['id' => $aiOwner->getKey(), 'name' => $aiOwner->name],
            'bio' => ProfileSerializer::bio($fields, $lang),
            'age' => $age,
            'isSelf' => $isSelf,
            'friendStatus' => $friendStatus,
            'adminUrl' => $adminUrl,
        ];
    }
}
