<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupEvent\Queries\ShowEvent;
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

#[Name('read-event-images')]
#[Title('Read the pictures on an event')]
#[Description('The pictures attached to an event, or to one of its comments, as image data. read-event says how many the event and each of its comments carry, in imageCount.')]
#[IsReadOnly]
#[AsMember]
class ReadEventImagesTool extends GroupEventTool
{
    use AnswersWithImages;

    public function handle(Request $request, ShowEvent $show, ImageCache $cache): Response|ResponseFactory
    {
        $validated = $request->validate([
            'event_id' => ['required', 'integer', 'min:1'],
            'comment_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            ...$this->pictureRules(),
        ]);

        $member = $this->member($request);
        $event = $show((int) $validated['event_id']);
        if ($event === null || ! GroupEventAccess::canViewEvent($event, $member)) {
            return $this->refused();
        }

        // Within the event the caller has just passed the gate on: a comment of another one refuses as an
        // id that names nothing does.
        $post = isset($validated['comment_id']) ? $event->comments()->whereKey((int) $validated['comment_id'])->first() : $event;

        return $post === null ? $this->refused() : $this->answerWithChosen($cache, $member, $this->slotRows($post->images()), $validated);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'event_id' => $schema->integer()->min(1)->required()
                ->description('The event to look at, as list-events reports it in eventId.'),
            'comment_id' => $schema->integer()->min(1)
                ->description('A comment of that event, as read-event reports it in comments[].id: its pictures rather than the event\'s own. Omit it for the event\'s.'),
            'size' => $this->sizeArgument($schema),
            'number' => $schema->integer()->min(1)
                ->description('The pictures in one slot, by the slot number the answer reports; an edit can leave a slot empty or fill it again, so it is not the order they were attached in, and nothing keeps a slot to one picture. Omit it for every picture, which is also the way to learn the numbers and ids.'),
            'image_id' => $schema->integer()->min(1)
                ->description('One picture exactly, by the id the answer reports beside its number; pass the same comment_id as the call that reported it.'),
        ];
    }
}
