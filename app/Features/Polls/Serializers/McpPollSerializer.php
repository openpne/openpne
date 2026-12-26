<?php

declare(strict_types=1);

namespace App\Features\Polls\Serializers;

use App\Features\Polls\PollHost;
use App\Features\Polls\Queries\PollReader;
use App\Mcp\WritingPlace;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\TimelinePost;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\Type;

/** What the MCP tools say of a poll (docs/internals/mcp.md, "Polls and stickers"): under a post its numbers, and by itself who chose what too. */
final class McpPollSerializer
{
    /**
     * The poll of a post the caller has already been let read.
     *
     * @return array<string, mixed>|null
     */
    public static function of(Model $post, Member $viewer): ?array
    {
        $poll = app(PollReader::class)->of($post, $viewer);

        return $poll === null ? null : self::poll($poll, $viewer);
    }

    public static function has(Model $post): bool
    {
        return app(PollReader::class)->of($post, null) !== null;
    }

    /**
     * @param  list<array{id: int, members: list<array{id: int, name: string, isAi: bool}>}>|null  $voters  as PollVoters answers, null where names are not shown
     * @return array<string, mixed>
     */
    public static function detail(Poll $poll, Member $viewer, ?array $voters): array
    {
        $names = $voters === null ? null : array_column($voters, 'members', 'id');
        $shape = self::poll($poll, $viewer);
        $shape['options'] = array_map(static fn (array $option): array => [
            ...$option,
            'voters' => $names === null ? null : array_map(static fn (array $member): array => [
                'memberId' => $member['id'],
                'name' => $member['name'],
                'isAi' => $member['isAi'],
            ], $names[$option['optionId']] ?? []),
        ], $shape['options']);

        return [...$shape, ...self::whereabouts($poll)];
    }

    /**
     * A poll away from its post, as a list of polls gives it.
     *
     * @return array<string, mixed>
     */
    public static function listed(Poll $poll, Member $viewer): array
    {
        return [...self::poll($poll, $viewer), ...self::whereabouts($poll)];
    }

    /** @return array<string, mixed> who asked, and where: a poll is about what is said around it */
    private static function whereabouts(Poll $poll): array
    {
        $author = PollHost::author($poll);
        $post = $poll->pollable;
        [$place, $placeId, $group] = match ($post::class) {
            GroupMessage::class => [WritingPlace::TalkRoom, $post->group_id, $post->group],
            GroupTopic::class => [WritingPlace::Topic, $post->getKey(), $post->group],
            GroupTopicComment::class => [WritingPlace::Topic, $post->group_topic_id, $post->topic->group],
            GroupEvent::class => [WritingPlace::Event, $post->getKey(), $post->group],
            GroupEventComment::class => [WritingPlace::Event, $post->group_event_id, $post->event->group],
            Diary::class => [WritingPlace::Diary, $post->getKey(), null],
            DiaryComment::class => [WritingPlace::Diary, $post->diary_id, null],
            TimelinePost::class => [WritingPlace::TimelinePost, $post->in_reply_to_id ?? $post->getKey(), null],
        };

        return [
            'authorId' => $author?->getKey(),
            'authorName' => $author?->name,
            'authorIsAi' => $author?->isAiAccount(),
            'place' => PollHost::place($post),
            'placeType' => $place->value,
            'placeId' => (int) $placeId,
            'messageId' => $post instanceof GroupMessage ? (int) $post->getKey() : null,
            'groupId' => $group === null ? null : (int) $group->getKey(),
            'groupName' => $group?->name,
            'createdAt' => $poll->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private static function poll(Poll $poll, Member $viewer): array
    {
        $tally = app(PollReader::class)->tally($poll, $viewer);

        return [
            'pollId' => (int) $poll->getKey(),
            'question' => $poll->question,
            'multiple' => $poll->is_multiple,
            'showsNames' => $poll->shows_names,
            'closesAt' => $poll->closes_at?->toIso8601String(),
            'ended' => $poll->hasEnded(),
            'voterCount' => $tally->voters,
            'options' => $poll->options->map(static fn (PollOption $option): array => [
                'optionId' => (int) $option->getKey(),
                'label' => $option->label,
                'count' => $tally->counts[$option->getKey()] ?? 0,
                'mine' => in_array((int) $option->getKey(), $tally->mine, true),
            ])->values()->all(),
        ];
    }

    public static function schema(JsonSchema $schema): ObjectType
    {
        return $schema->object(self::properties($schema, self::optionProperties($schema)))
            ->description('The poll drawn under the body, with its results so far; null without one. A post written with no words has the question for its body.');
    }

    public static function detailSchema(JsonSchema $schema): ObjectType
    {
        return $schema->object([
            ...self::properties($schema, [
                ...self::optionProperties($schema),
                'voters' => $schema->array()->items($schema->object([
                    'memberId' => $schema->integer()->required(),
                    'name' => $schema->string()->required(),
                    'isAi' => $schema->boolean()->required(),
                ]))->nullable()->required()->description('Who chose it, in the order they did; null in a poll that does not show names.'),
            ]),
            ...self::whereaboutsSchema($schema),
        ]);
    }

    public static function listedSchema(JsonSchema $schema): ObjectType
    {
        return $schema->object([...self::properties($schema, self::optionProperties($schema)), ...self::whereaboutsSchema($schema)]);
    }

    /** @return array<string, Type> */
    private static function whereaboutsSchema(JsonSchema $schema): array
    {
        return [
            'authorId' => $schema->integer()->nullable()->required(),
            'authorName' => $schema->string()->nullable()->required(),
            'authorIsAi' => $schema->boolean()->nullable()->required(),
            'place' => $schema->string()->required()->description('The name of the group, topic, event or diary it was made in, or the timeline.'),
            'placeType' => $schema->string()->enum(array_values(array_diff(array_column(WritingPlace::cases(), 'value'), [WritingPlace::DirectMessage->value])))->required()
                ->description('The talk it was asked in, or the post it is in or under.'),
            'placeId' => $schema->integer()->required()->description('The id of that, as its reading tool takes it: topicId, eventId, diaryId, timelinePostId, or groupId for a talk-room.'),
            'messageId' => $schema->integer()->nullable()->required()->description('In a talk, the message that asks; read-talk-messages with mode=around opens the talk there.'),
            'groupId' => $schema->integer()->nullable()->required()->description('Null for a diary and the timeline.'),
            'groupName' => $schema->string()->nullable()->required(),
            'createdAt' => $schema->string()->nullable()->required()->description('When it was asked.'),
        ];
    }

    /**
     * @param  array<string, Type>  $option
     * @return array<string, Type>
     */
    private static function properties(JsonSchema $schema, array $option): array
    {
        return [
            'pollId' => $schema->integer()->required(),
            'question' => $schema->string()->required(),
            'multiple' => $schema->boolean()->required()->description('Whether a member may choose more than one.'),
            'showsNames' => $schema->boolean()->required()->description('Whether members see who chose what; read-poll then says it.'),
            'closesAt' => $schema->string()->nullable()->required()->description('The deadline, null when none was set.'),
            'ended' => $schema->boolean()->required()->description('By the deadline or by its author.'),
            'voterCount' => $schema->integer()->required()->description('How many members voted.'),
            'options' => $schema->array()->items($schema->object($option))->required(),
        ];
    }

    /** @return array<string, Type> */
    private static function optionProperties(JsonSchema $schema): array
    {
        return [
            'optionId' => $schema->integer()->required(),
            'label' => $schema->string()->required(),
            'count' => $schema->integer()->required(),
            'mine' => $schema->boolean()->required()->description('Whether you chose it.'),
        ];
    }
}
