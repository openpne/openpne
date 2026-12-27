<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Timeline\Queries\ShowTimelinePost;
use App\Features\Timeline\Queries\ThreadReplies;
use App\Features\Timeline\Serializers\McpTimelineSerializer;
use App\Mcp\Attributes\AsMember;
use App\Models\TimelinePost;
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

#[Name('read-timeline-post')]
#[Title('Read a timeline post')]
#[Description('One timeline post and one page of the replies to it, oldest first. The id of a reply gives the post it answers, so the timelinePostId of the answer can differ from the one you asked for. While hasMoreReplies is true, read on by handing lastReplyId back as after_reply_id; later the same call gives the replies written since, and may give one you have again.')]
#[IsReadOnly]
#[AsMember]
class ReadTimelinePostTool extends TimelineTool
{
    public function handle(Request $request, ShowTimelinePost $show, ThreadReplies $replies, ReactionAggregates $reactions): Response|ResponseFactory
    {
        $validated = $request->validate([
            'timeline_post_id' => ['required', 'integer', 'min:1'],
            'after_reply_id' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        $member = $this->member($request);
        $post = $show($member, (int) $validated['timeline_post_id']);
        if ($post === null) {
            return $this->refused();
        }

        $page = $replies($post, (int) ($validated['after_reply_id'] ?? 0));

        return Response::structured(['post' => McpTimelineSerializer::thread(
            $post->loadCount('replies'),
            $page,
            $member,
            $reactions($member, TimelinePost::class, [(int) $post->getKey(), ...$page['rows']->modelKeys()]),
        )]);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Replies per page' => SettledFeed::SIZE];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'timeline_post_id' => $schema->integer()->min(1)->required()
                ->description('The post to read, as list-timeline-posts reports it in timelinePostId, or the number at the end of its address (/timeline/ and a number).'),
            'after_reply_id' => $schema->integer()->min(0)
                ->description('The lastReplyId of an earlier answer for this post, to read the replies after it; omit to start at the first.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['post' => McpTimelineSerializer::threadSchema($schema)->required()];
    }
}
