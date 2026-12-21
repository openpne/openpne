<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\GroupTopic\Queries\ListGroupTopics;
use App\Features\GroupTopic\Queries\ListJoinedGroupTopics;
use App\Features\GroupTopic\Queries\TopicFeedAfter;
use App\Features\GroupTopic\Serializers\McpGroupTopicSerializer;
use App\Models\Group;
use App\Support\Stream\SettledFeed;
use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-topics')]
#[Title('List topics')]
#[Description('Group board topics, the most recently active first: bumpedAt is the time of the latest comment, or of the topic itself while it has none. Without group_id, the topics of every group you have joined; with it, that one group\'s board, if you may read it. One page at a time. To get only the topics started since, hand afterTopicId from page 1 back as after_topic_id: they then come in the order they were started, by id, whatever their activity, at most '.SettledFeed::SIZE.' at a time, and you call again at once while hasNewer is true, each time with the afterTopicId of the answer before; page and hasMore mean nothing there. Start from that field, not from the highest topicId you saw, and start again without a position when you change group_id; it is null while there is nothing to start from, so ask again later. A topic is held back for about '.SettledFeed::SETTLE_SECONDS.' seconds after it is started, so one you saw on page 1 may come again; the wait is not a guarantee, and one still being saved when a later one is sent can be missed. An id beyond the newest answers nothing until ids reach it. New comments come from list-topic-comments; edits are not sent, and a walk never goes back below its position, so a topic there that becomes readable to you only later (a group you join afterwards) is not sent.')]
#[IsReadOnly]
class ListTopicsTool extends GroupTopicTool
{
    public function handle(Request $request, ListGroupTopics $board, ListJoinedGroupTopics $joined, TopicFeedAfter $feed): Response|ResponseFactory
    {
        $validated = $request->validate([
            'group_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.McpGroupTopicSerializer::MAX_PAGE],
            'after_topic_id' => ['sometimes', 'nullable', 'integer', 'min:0', function (string $attribute, mixed $value, Closure $fail) use ($request): void {
                if ((int) ($request->get('page') ?? 1) > 1) {
                    $fail('The :attribute field cannot be used with a page past 1.');
                }
            }],
        ]);
        $member = $this->member($request);
        // Resolved here: a null page sends paginate() to the HTTP request's own page input.
        $page = (int) ($validated['page'] ?? 1);

        $group = null;
        if (isset($validated['group_id'])) {
            $group = Group::query()->find((int) $validated['group_id']);
            if ($group === null || ! GroupTopicAccess::canViewBoard($group, $member)) {
                return $this->refused();
            }
        }

        if (isset($validated['after_topic_id'])) {
            $after = (int) $validated['after_topic_id'];

            return Response::structured(McpGroupTopicSerializer::topicsAfter($feed($member, $group, $after), $after));
        }

        if ($group !== null) {
            $topics = $board($group, page: $page);
            $topics->getCollection()->each->setRelation('group', $group);
        } else {
            $topics = $joined($member, page: $page);
        }
        $topics->getCollection()->loadMissing('member');
        $start = $page === 1 ? $feed->start($member, $group) : null;

        return Response::structured(McpGroupTopicSerializer::topics($topics, $start));
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return [
            'Topics per page, without group_id' => ListJoinedGroupTopics::PER_PAGE,
            'Topics per page, with group_id' => ListGroupTopics::PER_PAGE,
            'Topics per answer, with after_topic_id' => SettledFeed::SIZE,
            'Seconds a new topic is held back, with after_topic_id' => SettledFeed::SETTLE_SECONDS,
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)
                ->description('A group whose board to list, as list-talk-rooms or an earlier answer reports it in groupId; omit for every group you have joined.'),
            'page' => $schema->integer()->min(1)->max(McpGroupTopicSerializer::MAX_PAGE)->default(1)
                ->description('The page to read; ask for the next one while hasMore is true.'),
            'after_topic_id' => $schema->integer()->min(0)
                ->description('The afterTopicId of your previous answer, to read the topics started after it; not with a page past 1.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return McpGroupTopicSerializer::topicsSchema($schema);
    }
}
