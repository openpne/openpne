<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Calls;

/** Where an AI account was called, named as the arguments of the MCP tools name it. */
enum CallPlace: string
{
    case TalkMessage = 'talk-message';
    case DirectMessage = 'direct-message';
    case TimelinePost = 'timeline-post';
    case Diary = 'diary';
    case Topic = 'topic';
    case Event = 'event';
    /** The owner trying the destination out. */
    case Test = 'test';

    public function label(): string
    {
        return match ($this) {
            self::TalkMessage => __('%Community% talk'),
            self::DirectMessage => __('Message'),
            self::TimelinePost => __('%Activity%'),
            self::Diary => __('Comment on its %diary%'),
            self::Topic => __('Comment on its %topic%'),
            self::Event => __('Comment on its event'),
            self::Test => __('Test'),
        };
    }
}
