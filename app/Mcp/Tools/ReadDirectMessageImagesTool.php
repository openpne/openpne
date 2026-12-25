<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\DirectMessage\ConversationScope;
use App\Files\ImageCache;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Tools\Concerns\AnswersWithImages;
use App\Models\DirectMessage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('read-direct-message-images')]
#[Title('Read the pictures on a direct message')]
#[Description('The pictures attached to one message of your direct-message conversation with a member, as image data. read-direct-messages says which messages have any, in imageCount.')]
#[IsReadOnly]
#[AsMember]
class ReadDirectMessageImagesTool extends DirectMessageTool
{
    use AnswersWithImages;

    public function handle(Request $request, ImageCache $cache): Response|ResponseFactory
    {
        $validated = $request->validate([
            'member_id' => ['required', 'integer', 'min:1'],
            'message_id' => ['required', 'integer', 'min:1'],
            ...$this->pictureRules(),
        ]);

        $viewer = $this->member($request);
        $counterpart = self::counterpart($viewer, (int) $validated['member_id']);

        // The conversation read-direct-messages pages through: a message trashed on the caller's side,
        // a draft and one of another conversation refuse as an id that names nothing does.
        $message = $counterpart === null ? null : ConversationScope::apply(DirectMessage::query(), $viewer, $counterpart)
            ->whereKey((int) $validated['message_id'])
            ->first();

        return $message === null ? $this->refused() : $this->answerWithChosen($cache, $viewer, $this->slotRows($message->files()), $validated);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'member_id' => $schema->integer()->min(1)->required()
                ->description('The other member of the conversation, as list-conversations reports it in memberId.'),
            'message_id' => $schema->integer()->min(1)->required()
                ->description('The message to look at, as read-direct-messages reports it in id.'),
            'size' => $this->sizeArgument($schema),
            'number' => $schema->integer()->min(1)
                ->description('The pictures in one slot, by the slot number the answer reports; nothing keeps a slot to one picture. Omit it for every picture, which is also the way to learn the numbers and ids.'),
            'image_id' => $schema->integer()->min(1)
                ->description('One picture exactly, by the id the answer reports beside its number.'),
        ];
    }
}
