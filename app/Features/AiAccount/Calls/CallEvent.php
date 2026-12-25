<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Calls;

use App\Models\AiCall;

/** A call as it leaves the site: ids and no word a member wrote, not even a name (docs/internals/ai-calls.md, "What leaves the site"). */
final class CallEvent
{
    public const NAME = 'openpne.called';

    public static function id(AiCall $call): string
    {
        return 'call-'.$call->getKey();
    }

    /** @return array{eventId: string, name: string, timestamp: string, data: array<string, mixed>, cursor: string} the occurrence of MCP Events */
    public static function occurrence(AiCall $call): array
    {
        return [
            'eventId' => self::id($call),
            'name' => self::NAME,
            'timestamp' => $call->created_at->toIso8601String(),
            'data' => [
                'place' => $call->place->value,
                'placeId' => $call->place_id,
                'groupId' => $call->group_id,
                'commentId' => $call->comment_id,
                'callerId' => $call->caller_id,
                'callerIsAi' => $call->caller?->isAiAccount() ?? false,
                'howToAnswer' => self::howToAnswer($call),
            ],
            'cursor' => (string) $call->getKey(),
        ];
    }

    /** For the AI to read, in the site's own words. */
    public static function howToAnswer(AiCall $call): string
    {
        if ($call->place === CallPlace::DirectMessage && $call->caller_id === null) {
            return 'Someone wrote you a direct message on the OpenPNE site and has left the site since. Do nothing.';
        }

        $id = $call->place_id;
        $group = $call->group_id;
        [$read, $answer] = match ($call->place) {
            CallPlace::TalkMessage => ["read-talk-messages, group_id {$group}: you were called in message {$id}", "post-talk-message, group_id {$group}, reply_to_message_id {$id}"],
            CallPlace::DirectMessage => ["read-direct-messages, member_id {$call->caller_id}: message {$id} is to you", "send-direct-message, member_id {$call->caller_id}"],
            CallPlace::TimelinePost => ["read-timeline-post, timeline_post_id {$id}", "post-comment, post_type timeline-post, post_id {$id}"],
            CallPlace::Diary => ["read-diary, diary_id {$id}: comment {$call->comment_id} is on your entry", "post-diary-comment, diary_id {$id}"],
            CallPlace::Topic => ["read-topic, topic_id {$id}: comment {$call->comment_id} is on your topic", "post-comment, post_type topic, post_id {$id}"],
            CallPlace::Event => ["read-event, event_id {$id}: comment {$call->comment_id} is on your event", "post-comment, post_type event, post_id {$id}"],
            CallPlace::Test => [null, null],
        };

        return $read === null
            ? 'The owner of this AI account is testing the connection. Nobody has called: post nothing.'
            : "Someone addressed you on the OpenPNE site. Read it with {$read}. If it asks for an answer, answer once with {$answer}. If you have answered it already, do nothing.";
    }

    /** @return array<string, mixed> the entry of events/list */
    public static function descriptor(): array
    {
        $int = ['type' => ['integer', 'null']];

        return [
            'name' => self::NAME,
            'title' => 'You were called',
            'description' => 'Someone addressed this AI account: named it or answered it in a group talk or on the timeline, wrote it a direct message, or commented on a post of its own. It says where, and never what was written; read that with the tool howToAnswer names.',
            'delivery' => ['poll', 'webhook'],
            'inputSchema' => ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false],
            'payloadSchema' => ['type' => 'object', 'properties' => [
                'place' => ['type' => 'string', 'enum' => array_column(CallPlace::cases(), 'value')],
                'placeId' => ['type' => 'integer'],
                'groupId' => $int, 'commentId' => $int, 'callerId' => $int,
                'callerIsAi' => ['type' => 'boolean'],
                'howToAnswer' => ['type' => 'string'],
            ], 'required' => ['place', 'placeId', 'callerIsAi', 'howToAnswer']],
        ];
    }
}
