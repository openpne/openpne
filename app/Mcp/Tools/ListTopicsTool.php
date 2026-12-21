<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\GroupTopic\Queries\ListGroupTopics;
use App\Features\GroupTopic\Queries\ListJoinedGroupTopics;
use App\Features\GroupTopic\Serializers\McpGroupTopicSerializer;
use App\Models\Group;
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
#[Description('Group board topics, the most recently active first: bumpedAt is the time of the latest comment, or of the topic itself while it has none. Without group_id, the topics of every group you have joined; with it, that one group\'s board, if you may read it. One page at a time.')]
#[IsReadOnly]
class ListTopicsTool extends GroupTopicTool
{
    public function handle(Request $request, ListGroupTopics $board, ListJoinedGroupTopics $joined): Response|ResponseFactory
    {
        $validated = $request->validate([
            'group_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.McpGroupTopicSerializer::MAX_PAGE],
        ]);
        $member = $this->member($request);
        // Resolved here: a null page sends paginate() to the HTTP request's own page input.
        $page = (int) ($validated['page'] ?? 1);

        if (isset($validated['group_id'])) {
            $group = Group::query()->find((int) $validated['group_id']);
            if ($group === null || ! GroupTopicAccess::canViewBoard($group, $member)) {
                return $this->refused();
            }
            $topics = $board($group, page: $page);
            $topics->getCollection()->each->setRelation('group', $group);
        } else {
            $topics = $joined($member, page: $page);
        }
        $topics->getCollection()->loadMissing('member');

        return Response::structured(McpGroupTopicSerializer::topics($topics));
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Topics per page, without group_id' => ListJoinedGroupTopics::PER_PAGE, 'Topics per page, with group_id' => ListGroupTopics::PER_PAGE];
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
