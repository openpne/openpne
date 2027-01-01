<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Features\Post\PostKind as Stored;
use App\Support\Feature;

/** What a tool that serves several kinds of post calls each of them, in its arguments and its answers alike. */
enum PostKind: string
{
    case Diary = 'diary';
    case DiaryComment = 'diary-comment';
    case TimelinePost = 'timeline-post';
    case TalkMessage = 'talk-message';
    case Topic = 'topic';
    case TopicComment = 'topic-comment';
    case Event = 'event';
    case EventComment = 'event-comment';

    public function feature(): Feature
    {
        return $this->stored()->feature();
    }

    public function stored(): Stored
    {
        return match ($this) {
            self::Diary => Stored::Diary,
            self::DiaryComment => Stored::DiaryComment,
            self::TimelinePost => Stored::Timeline,
            self::TalkMessage => Stored::Talk,
            self::Topic => Stored::Topic,
            self::TopicComment => Stored::TopicComment,
            self::Event => Stored::Event,
            self::EventComment => Stored::EventComment,
        };
    }

    /** Where the id of one is found, for the description of an argument. */
    public function idSource(): string
    {
        return match ($this) {
            self::Diary => 'diaryId',
            self::DiaryComment => 'the id of a comment in read-diary',
            self::TimelinePost => 'timelinePostId, of a post or a reply',
            self::TalkMessage => 'the id of a message in read-talk-messages',
            self::Topic => 'topicId',
            self::TopicComment => 'the id of a comment in read-topic',
            self::Event => 'eventId',
            self::EventComment => 'the id of a comment in read-event',
        };
    }
}
