<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Files\ImageCache;
use App\Mcp\Tools\Concerns\AnswersWithImages;
use App\Models\GroupMessage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('read-talk-message-images')]
#[Title('Read the pictures on a talk message')]
#[Description('The pictures attached to one message of a group talk room, as image data. read-talk-messages says which messages have any, in imageCount.')]
#[IsReadOnly]
class ReadTalkMessageImagesTool extends TalkTool
{
    use AnswersWithImages;

    public function handle(Request $request, ImageCache $cache): Response|ResponseFactory
    {
        $validated = $request->validate([
            'group_id' => ['required', 'integer', 'min:1'],
            'message_id' => ['required', 'integer', 'min:1'],
            ...$this->pictureRules(),
        ]);

        $member = $this->member($request);
        $group = $this->readableRoom($member, (int) $validated['group_id']);
        if ($group === null) {
            return $this->refused();
        }

        // Scoped to the room the caller just passed the gate on: a message of another room is no more
        // distinguishable here than an id that names nothing.
        $message = GroupMessage::query()
            ->where('group_id', $group->getKey())
            ->whereKey((int) $validated['message_id'])
            ->first();

        return $message === null ? $this->refused() : $this->answerWithChosen($cache, $member, $this->slotRows($message->images()), $validated);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)->required()
                ->description('The room the message is in, as list-talk-rooms reports it in groupId.'),
            'message_id' => $schema->integer()->min(1)->required()
                ->description('The message to look at, as read-talk-messages reports it in id.'),
            'size' => $this->sizeArgument($schema),
            'number' => $schema->integer()->min(1)
                ->description('The pictures in one slot of the message, numbered from 1 in the order they were attached; nothing keeps a slot to one picture, and the answer tells two apart by id. Omit it for every picture on the message, which is also the way to learn the numbers and ids.'),
            'image_id' => $schema->integer()->min(1)
                ->description('One picture exactly, by the id the answer reports beside its number.'),
        ];
    }
}
