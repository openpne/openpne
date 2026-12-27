<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\GroupTopic\GroupTopicCommentThread;
use App\Features\GroupTopic\Queries\ShowTopic;
use App\Features\GroupTopic\Serializers\McpGroupTopicSerializer;
use App\Features\Reactions\Queries\ReactionAggregates;
use App\Models\GroupTopicComment;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('read-topic')]
#[Title('Read a topic')]
#[Description('One group board topic — its whole body as plain text and one page of its comments, oldest first. While hasMoreComments is true, read on by handing lastTopicCommentId back as after_topic_comment_id.')]
#[IsReadOnly]
class ReadTopicTool extends GroupTopicTool
{
    public function handle(Request $request, ShowTopic $show, ReactionAggregates $reactions): Response|ResponseFactory
    {
        $validated = $request->validate([
            'topic_id' => ['required', 'integer', 'min:1'],
            'after_topic_comment_id' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        $member = $this->member($request);
        $topic = $show((int) $validated['topic_id']);
        if ($topic === null || ! GroupTopicAccess::canViewTopic($topic, $member)) {
            return $this->refused();
        }

        $after = isset($validated['after_topic_comment_id']) ? (int) $validated['after_topic_comment_id'] : null;
        $rows = $topic->comments()
            ->with(['member', 'pictureSticker.file'])
            ->withCount(['pictures', 'nonPictures'])
            ->when($after !== null, fn ($query) => $query->where('id', '>', $after))
            ->orderBy('id')
            ->limit(GroupTopicCommentThread::SIZE + 1)
            ->get();
        $comments = $rows->take(GroupTopicCommentThread::SIZE);

        return Response::structured(['topic' => McpGroupTopicSerializer::detail(
            $topic,
            $comments,
            $rows->count() > GroupTopicCommentThread::SIZE,
            $after,
            $member,
            $reactions->of($member, $topic),
            $reactions($member, GroupTopicComment::class, $comments->modelKeys()),
        )]);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Comments per page' => GroupTopicCommentThread::SIZE];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'topic_id' => $schema->integer()->min(1)->required()
                ->description('The topic to read, as list-topics reports it in topicId.'),
            'after_topic_comment_id' => $schema->integer()->min(0)
                ->description('The lastTopicCommentId of an earlier answer for this topic, to read the comments after it; omit to start at the first.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['topic' => McpGroupTopicSerializer::detailSchema($schema)->required()];
    }
}
