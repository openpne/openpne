<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTopic\GroupTopicAccess;
use App\Features\GroupTopic\Queries\ShowTopic;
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

#[Name('read-topic-images')]
#[Title('Read the pictures on a topic')]
#[Description('The pictures attached to a topic, or to one of its comments, as image data. read-topic says how many the topic and each of its comments carry, in imageCount.')]
#[IsReadOnly]
#[AsMember]
class ReadTopicImagesTool extends GroupTopicTool
{
    use AnswersWithImages;

    public function handle(Request $request, ShowTopic $show, ImageCache $cache): Response|ResponseFactory
    {
        $validated = $request->validate([
            'topic_id' => ['required', 'integer', 'min:1'],
            'comment_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            ...$this->pictureRules(),
        ]);

        $member = $this->member($request);
        $topic = $show((int) $validated['topic_id']);
        if ($topic === null || ! GroupTopicAccess::canViewTopic($topic, $member)) {
            return $this->refused();
        }

        // Within the topic the caller has just passed the gate on: a comment of another one refuses as an
        // id that names nothing does.
        $post = isset($validated['comment_id']) ? $topic->comments()->whereKey((int) $validated['comment_id'])->first() : $topic;

        return $post === null ? $this->refused() : $this->answerWithChosen($cache, $member, $this->slotRows($post->images()), $validated);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'topic_id' => $schema->integer()->min(1)->required()
                ->description('The topic to look at, as list-topics reports it in topicId.'),
            'comment_id' => $schema->integer()->min(1)
                ->description('A comment of that topic, as read-topic reports it in comments[].id: its pictures rather than the topic\'s own. Omit it for the topic\'s.'),
            'size' => $this->sizeArgument($schema),
            'number' => $schema->integer()->min(1)
                ->description('The pictures in one slot, by the slot number the answer reports; an edit can leave a slot empty or fill it again, so it is not the order they were attached in, and nothing keeps a slot to one picture. Omit it for every picture, which is also the way to learn the numbers and ids.'),
            'image_id' => $schema->integer()->min(1)
                ->description('One picture exactly, by the id the answer reports beside its number; pass the same comment_id as the call that reported it.'),
        ];
    }
}
