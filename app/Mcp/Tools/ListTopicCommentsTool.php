<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\GroupTopic\Queries\TopicCommentFeed;
use App\Features\GroupTopic\Serializers\McpGroupTopicSerializer;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Models\Group;
use App\Models\GroupTopicComment;
use App\Support\Stream\SettledFeed;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-topic-comments')]
#[Title('List new topic comments')]
#[Description('The latest comments on the board topics you may read, oldest first; group_id narrows it to one board. To follow what is written from now on, hand lastTopicCommentId back as after_topic_comment_id with the same group_id, again at once while hasMore is true. '.SettledFeed::WAIT)]
#[IsReadOnly]
class ListTopicCommentsTool extends GroupTopicTool
{
    public function handle(Request $request, TopicCommentFeed $feed, ReactionAggregates $reactions): Response|ResponseFactory
    {
        $validated = $request->validate([
            'group_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'after_topic_comment_id' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);
        $member = $this->member($request);

        $group = null;
        if (isset($validated['group_id'])) {
            $group = Group::query()->find((int) $validated['group_id']);
            if ($group === null || ! GroupTopicAccess::canViewBoard($group, $member)) {
                return $this->refused();
            }
        }
        $after = isset($validated['after_topic_comment_id']) ? (int) $validated['after_topic_comment_id'] : null;

        $page = $feed($member, $group, $after);

        return Response::structured(McpGroupTopicSerializer::commentFeed(
            $page,
            $after,
            $member,
            $reactions($member, GroupTopicComment::class, $page['rows']->modelKeys()),
        ));
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Comments per answer' => SettledFeed::SIZE, 'Seconds a new comment may be held back' => SettledFeed::SETTLE_SECONDS];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)
                ->description('One board to follow, as list-topics reports it in groupId; omit for every board you may read.'),
            'after_topic_comment_id' => $schema->integer()->min(0)
                ->description('The lastTopicCommentId of your previous call, not a comment id from read-topic; omit on the first.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return McpGroupTopicSerializer::commentFeedSchema($schema);
    }
}
