<?php

namespace App\Features\Group\Serializers;

use App\Features\Group\GroupRole;
use App\Features\Group\Queries\CategoryGroups;
use App\Features\GroupCalendar\Serializers\CalendarSerializer;
use App\Features\GroupEvent\Serializers\GroupEventSerializer;
use App\Features\GroupTodo\Serializers\TodoSerializer;
use App\Features\GroupTopic\Serializers\GroupTopicSerializer;
use App\Features\Home\Serializers\PageSections;
use App\Files\CoverRungs;
use App\LinkCard\BodyAttachments;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use Illuminate\Support\Collection;

/**
 * Everything arrives already decided: the controller resolves the viewer's role, the read gates and
 * the rows behind them, once for Classic and Modern. The picture strip is gathered here behind the
 * gates the controller answered; the same-category groups take none (CategoryGroups).
 */
final class GroupPageSerializer
{
    /**
     * @param  list<string>  $leavingAiAccounts  names of the viewer's AI accounts that leave with them
     * @param  Collection<int, GroupMember>  $members  the 9-face preview, `member.avatar.file` loaded
     * @param  Collection<int, GroupTopic>|null  $recentTopics  null = the viewer may not read the boards
     * @param  Collection<int, GroupEvent>|null  $recentEvents
     * @param  array{body: string, author: array|null, createdAt: string}|null  $talkPreview
     * @param  array{entries: Collection<int, GroupCalendarEntry>, days: array<int, list<string>>, events: Collection<int, GroupEvent>, cut: bool}|null  $upcoming  null = the viewer may not read the calendar
     * @param  array{todos: Collection<int, Todo>, plain: Collection<int, TodoList>}|null  $todos  null = they are not the viewer's to see
     * @return array{group: array{id: int, name: string, coverUrl: string|null, coverUrlLarge: string|null, avatarUrl: string|null, avatarUrlLarge: string|null, color: string|null, avatarColor: null, isAi: false, bio: string|null, bioVideos: list<array{id: string, start: int|null, url: string, source: string, card: null}>, memberCount: int, categoryName: string|null, registerPolicy: string}, viewerRole: string|null, isPending: bool, isTransferNominee: bool, transferNote: string|null, canManage: bool, canJoin: bool, canLeave: bool, leavingAiAccounts: list<string>, members: list<array>, categoryGroups: list<array>, recentTopics: list<array>|null, canPostTopic: bool, recentEvents: list<array>|null, canPostEvent: bool, canViewTalk: bool, talkPreview: array|null, talkUnread: int, about: array, upcoming: array{entries: list<array>, events: list<array>}|null, todos: array{todos: list<array<string, mixed>>, plain: list<array{id: int, name: string, left: int}>}|null, recentPhotos: list<array>}
     */
    public static function page(
        Member $viewer,
        Group $group,
        ?GroupRole $role,
        bool $isPending,
        bool $isTransferNominee,
        ?string $transferNote,
        bool $canManage,
        bool $canJoin,
        bool $canLeave,
        array $leavingAiAccounts,
        Collection $members,
        ?Collection $recentTopics,
        bool $canPostTopic,
        ?Collection $recentEvents,
        bool $canPostEvent,
        bool $canViewTalk,
        ?array $talkPreview,
        int $talkUnread,
        array $about,
        ?array $upcoming,
        ?array $todos,
        array $eventParts,
    ): array {
        return [
            'group' => self::identity($group),
            'viewerRole' => $role?->slug(),
            'isPending' => $isPending,
            'isTransferNominee' => $isTransferNominee,
            'transferNote' => $transferNote,
            'canManage' => $canManage,
            'canJoin' => $canJoin,
            'canLeave' => $canLeave,
            'leavingAiAccounts' => $leavingAiAccounts,
            'members' => PageSections::people($members->pluck('member')),
            'categoryGroups' => self::categoryGroups($group),
            'recentTopics' => $recentTopics === null ? null : GroupTopicSerializer::summaries($recentTopics),
            'canPostTopic' => $canPostTopic,
            'recentEvents' => $recentEvents === null ? null : GroupEventSerializer::summaries($recentEvents, $eventParts),
            'canPostEvent' => $canPostEvent,
            'canViewTalk' => $canViewTalk,
            'talkPreview' => $talkPreview,
            'talkUnread' => $talkUnread,
            'about' => $about,
            'upcoming' => $upcoming === null ? null : CalendarSerializer::items($upcoming, $eventParts),
            'todos' => $todos === null ? null : TodoSerializer::ahead($todos),
            // The board collections are null exactly when their read gate refused.
            'recentPhotos' => GroupPhotoSerializer::strip($viewer, $group, ['talk' => $canViewTalk, 'topic' => $recentTopics !== null, 'event' => $recentEvents !== null]),
        ];
    }

    /**
     * avatarColor / isAi are the shared header's member fields; a group has `color` in place of the first and no AI mark.
     *
     * @return array{id: int, name: string, coverUrl: string|null, coverUrlLarge: string|null, avatarUrl: string|null, avatarUrlLarge: string|null, color: string|null, avatarColor: null, isAi: false, bio: string|null, bioVideos: list<array{id: string, start: int|null, url: string, source: string, card: null}>, memberCount: int, categoryName: string|null, registerPolicy: string}
     */
    private static function identity(Group $group): array
    {
        $file = $group->image;

        return [
            'id' => $group->getKey(),
            'name' => $group->name,
            ...CoverRungs::of($group->cover?->file),
            'avatarUrl' => $file?->thumbnailUrl(180, 180, square: true),
            'avatarUrlLarge' => $file?->thumbnailUrl(320, 320, square: true),
            'color' => $group->color?->value,
            'avatarColor' => null,
            'isAi' => false,
            'bio' => $group->description,
            'bioVideos' => BodyAttachments::videos($group->description),
            'memberCount' => $group->members_count ?? $group->loadCount('members')->members_count,
            'categoryName' => $group->category?->name,
            'registerPolicy' => $group->register_policy->slug(),
        ];
    }

    /**
     * @return list<array{id: int, name: string, imageUrl: string|null, color: string|null, href: string, memberCount: int}>
     */
    private static function categoryGroups(Group $group): array
    {
        return (new CategoryGroups)->take($group)->map(fn (Group $related): array => [
            'id' => $related->getKey(),
            'name' => $related->name,
            'imageUrl' => $related->image?->thumbnailUrl(320, 320, square: true),
            'color' => $related->color?->value,
            'href' => "/groups/{$related->getKey()}",
            'memberCount' => $related->members_count,
        ])->values()->all();
    }
}
