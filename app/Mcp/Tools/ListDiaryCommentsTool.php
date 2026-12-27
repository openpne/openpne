<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Diary\Queries\DiaryCommentFeed;
use App\Features\Diary\Serializers\McpDiarySerializer;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Models\DiaryComment;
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

#[Name('list-diary-comments')]
#[Title('List new diary comments')]
#[Description('The latest comments on the diaries open to all members, oldest first. To follow what is written from now on, hand lastDiaryCommentId back as after_diary_comment_id, again at once while hasMore is true. '.SettledFeed::WAIT)]
#[IsReadOnly]
class ListDiaryCommentsTool extends DiaryTool
{
    public function handle(Request $request, DiaryCommentFeed $feed, ReactionAggregates $reactions): Response|ResponseFactory
    {
        $validated = $request->validate([
            'after_diary_comment_id' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);
        $after = isset($validated['after_diary_comment_id']) ? (int) $validated['after_diary_comment_id'] : null;

        $member = $this->member($request);

        $page = $feed($member, $after);

        return Response::structured(McpDiarySerializer::commentFeed(
            $page,
            $after,
            $member,
            $reactions($member, DiaryComment::class, $page['rows']->modelKeys()),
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
            'after_diary_comment_id' => $schema->integer()->min(0)
                ->description('The lastDiaryCommentId of your previous call, not a comment id from read-diary; omit on the first.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return McpDiarySerializer::commentFeedSchema($schema);
    }
}
