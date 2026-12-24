<?php

declare(strict_types=1);

namespace App\Features\Group;

/** What in a group carries pictures. The values are the wire's, and settle the order of two posts of one second and one id. */
enum GroupPhotoSource: string
{
    case Event = 'event';
    case EventComment = 'eventComment';
    case Talk = 'talk';
    case Topic = 'topic';
    case TopicComment = 'topicComment';

    public function isComment(): bool
    {
        return $this === self::EventComment || $this === self::TopicComment;
    }

    /** The key of GroupPlace::openSections() the source is read behind. */
    public function section(): string
    {
        return match ($this) {
            self::Event, self::EventComment => 'event',
            self::Talk => 'talk',
            self::Topic, self::TopicComment => 'topic',
        };
    }
}
