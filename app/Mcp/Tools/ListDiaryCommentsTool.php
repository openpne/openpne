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
#[Description('Comments on the diary entries open to the whole membership, across every author and old entries included, oldest first. Hand lastDiaryCommentId back as after_diary_comment_id to get the comments added since, and call again at once while hasMore is true; without it you get the latest ones, as a place to start, except those of the last '.SettledFeed::SETTLE_SECONDS.' seconds, which the next call sends. '.SettledFeed::WAIT.' A walk never goes back below its position, so a comment there that becomes readable to you only later (an entry opened up afterwards) is not sent. As in list-diaries, entries for friends only or private are not included, not even your own.')]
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
                ->description('The lastDiaryCommentId of your previous call; omit on the first. A comment id from read-diary is not a position here.'),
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
