<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Features\Diary\Actions\CreateComment;
use App\Features\Diary\Queries\ShowDiary;
use App\Features\GroupEvent\Actions\CreateEventComment;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Features\GroupTopic\Actions\CreateTopicComment;
use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\Timeline\Actions\CreateReply;
use App\Features\Timeline\Queries\ShowTimelinePost;
use App\Features\Timeline\TimelinePosting;
use App\Mcp\WritingPlace;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\TimelinePost;
use Closure;

/** For a tool that writes one thing under any post or in a talk; each place keeps its gate and its Action. */
trait WritesInAPlace
{
    /**
     * @param  Closure(?Group): array<string, mixed>  $content  the arguments of the Action, `body` among them, asked for only behind the place's own gate
     * @return DiaryComment|TimelinePost|GroupTopicComment|GroupEventComment|GroupMessage|null null where the member may not write
     */
    private static function writeIn(Member $member, WritingPlace $place, int $id, Closure $content): DiaryComment|TimelinePost|GroupTopicComment|GroupEventComment|GroupMessage|null
    {
        switch ($place) {
            case WritingPlace::Diary:
                $diary = app(ShowDiary::class)($member, $id);

                return $diary === null ? null : app(CreateComment::class)($member, $diary, ...$content(null));

            case WritingPlace::TimelinePost:
                $root = app(ShowTimelinePost::class)($member, $id);

                return $root === null ? null : app(CreateReply::class)($member, $root, ...$content(null));

            case WritingPlace::Topic:
                $topic = GroupTopic::find($id);

                return $topic?->group === null || ! GroupTopicAccess::canComment($topic, $member)
                    ? null : app(CreateTopicComment::class)($member, $topic, ...$content($topic->group));

            case WritingPlace::Event:
                $event = GroupEvent::find($id);

                return $event?->group === null || ! GroupEventAccess::canComment($event, $member)
                    ? null : app(CreateEventComment::class)($member, $event, ...$content($event->group));

            case WritingPlace::TalkRoom:
                $group = Group::find($id);

                return $group === null || ! GroupTalkAccess::canPost($group, $member)
                    ? null : app(CreateGroupMessage::class)($member, $group, ...$content($group));

            case WritingPlace::DirectMessage:
                return null;
        }
    }

    private static function isOpen(WritingPlace $place): bool
    {
        return $place->feature()->enabled() && ($place !== WritingPlace::TimelinePost || TimelinePosting::enabled());
    }

    /**
     * @param  list<WritingPlace>  $places
     * @return list<string>
     */
    private static function values(array $places): array
    {
        return array_map(fn (WritingPlace $place): string => $place->value, $places);
    }

    /** @param  list<WritingPlace>  $places */
    private static function idDescription(array $places): string
    {
        return 'Which one, by the id the reading tools give. '
            .implode('; ', array_map(fn (WritingPlace $place): string => $place->value.': '.$place->idSource(), $places)).'.';
    }
}
