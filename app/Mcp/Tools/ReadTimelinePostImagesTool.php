<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Timeline\Queries\ShowTimelinePost;
use App\Files\ImageCache;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Tools\Concerns\AnswersWithImages;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('read-timeline-post-images')]
#[Title('Read the pictures on a timeline post')]
#[Description('The pictures attached to one timeline post, or to one reply, as image data. list-timeline-posts and read-timeline-post say which have any, in imageCount.')]
#[IsReadOnly]
#[AsMember]
class ReadTimelinePostImagesTool extends TimelineTool
{
    use AnswersWithImages;

    public function handle(Request $request, ShowTimelinePost $show, ImageCache $cache): Response|ResponseFactory
    {
        $validated = $request->validate([
            'timeline_post_id' => ['required', 'integer', 'min:1'],
            ...$this->pictureRules(),
        ]);

        $member = $this->member($request);
        $id = (int) $validated['timeline_post_id'];

        // The thread's gate, then the post asked for: a reply's id answers with its thread's first post.
        $thread = $show($member, $id);
        $post = $thread === null || $thread->getKey() === $id ? $thread : $thread->replies()->whereKey($id)->first();

        return $post === null ? $this->refused() : $this->answerWithChosen($cache, $member, $this->slotRows($post->images()), $validated);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'timeline_post_id' => $schema->integer()->min(1)->required()
                ->description('The post or the reply to look at, as list-timeline-posts and read-timeline-post report it in timelinePostId.'),
            'size' => $this->sizeArgument($schema),
            'number' => $schema->integer()->min(1)
                ->description('The pictures in one slot, numbered from 1 in the order they were attached; nothing keeps a slot to one picture, and the answer tells two apart by id. Omit it for every picture, which is also the way to learn the numbers and ids.'),
            'image_id' => $schema->integer()->min(1)
                ->description('One picture exactly, by the id the answer reports beside its number.'),
        ];
    }
}
