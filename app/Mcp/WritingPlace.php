<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Support\Feature;

/** Where send-sticker and post-poll write: the comments of a post, or a conversation. */
enum WritingPlace: string
{
    case Diary = 'diary';
    case TimelinePost = 'timeline-post';
    case Topic = 'topic';
    case Event = 'event';
    case TalkRoom = 'talk-room';
    case DirectMessage = 'direct-message';

    public function feature(): Feature
    {
        return match ($this) {
            self::Diary => Feature::Diary,
            self::TimelinePost => Feature::Timeline,
            self::Topic => Feature::GroupTopic,
            self::Event => Feature::GroupEvent,
            self::TalkRoom => Feature::GroupTalk,
            self::DirectMessage => Feature::DirectMessage,
        };
    }

    /** What `to_id` names there, for the description of the argument. */
    public function idSource(): string
    {
        return match ($this) {
            self::Diary => 'diaryId',
            self::TimelinePost => 'timelinePostId, of a post or a reply',
            self::Topic => 'topicId',
            self::Event => 'eventId',
            self::TalkRoom => 'groupId',
            self::DirectMessage => 'the memberId of who receives it',
        };
    }

    /** What is written there is called by the tools that take a post_type; a direct message has no such name. */
    public function sentAs(): ?PostKind
    {
        return match ($this) {
            self::Diary => PostKind::DiaryComment,
            self::TimelinePost => PostKind::TimelinePost,
            self::Topic => PostKind::TopicComment,
            self::Event => PostKind::EventComment,
            self::TalkRoom => PostKind::TalkMessage,
            self::DirectMessage => null,
        };
    }
}
