<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\DirectMessage\ConversationCursor;
use App\Features\DirectMessage\ConversationScope;
use App\Features\DirectMessage\Queries\ConversationMessages;
use App\Features\DirectMessage\Serializers\McpConversationSerializer;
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

#[Name('read-direct-messages')]
#[Title('Read a direct-message conversation')]
#[Description('One page of your direct-message conversation with a member, oldest message first. Read the newest page, then walk back with mode=before or forward with mode=after, handing back a cursor the previous page returned. To open it at one message that search or a notification named, use mode=around with its message_id. Reading marks nothing read; mark-direct-messages-read does.')]
#[IsReadOnly]
class ReadDirectMessagesTool extends DirectMessageTool
{
    private const MODES = ['latest', 'before', 'after', 'around'];

    public function handle(Request $request, ConversationMessages $messages): Response|ResponseFactory
    {
        $validated = $request->validate([
            'member_id' => ['required', 'integer', 'min:1'],
            'mode' => ['sometimes', 'string', 'in:'.implode(',', self::MODES)],
            'cursor' => ['nullable', 'string', 'required_if:mode,before', 'required_if:mode,after'],
            'message_id' => ['nullable', 'integer', 'min:1', 'required_if:mode,around', 'prohibited_if:mode,latest,before,after'],
        ]);

        $viewer = $this->member($request);
        $counterpart = self::counterpart($viewer, (int) $validated['member_id']);
        if ($counterpart === null) {
            return $this->refused();
        }

        $mode = $validated['mode'] ?? (isset($validated['message_id']) ? 'around' : 'latest');
        $middle = $mode === 'around' ? ConversationScope::apply(DirectMessage::query(), $viewer, $counterpart)->find((int) $validated['message_id']) : null;
        if ($mode === 'around' && $middle === null) {
            return $this->refused();
        }
        // A cursor that does not parse is refused rather than read as "no cursor", for the reason
        // talk's is: a client told "here is the newest page" would loop over it forever.
        $cursor = match ($mode) {
            'latest' => null,
            'around' => ConversationCursor::of($middle),
            default => ConversationCursor::tryParse($validated['cursor'] ?? null),
        };
        if ($mode !== 'latest' && $cursor === null) {
            return $this->refused();
        }

        // A member the caller has never written with is an empty conversation, not a refusal: the
        // screen opens one the same way, and saying otherwise would tell who has written to whom.
        $page = match ($mode) {
            'before' => $messages->before($viewer, $counterpart, $cursor),
            'after' => $messages->after($viewer, $counterpart, $cursor),
            'around' => $messages->around($viewer, $counterpart, $cursor),
            default => $messages->latest($viewer, $counterpart),
        };

        return Response::structured([
            'memberId' => (int) $counterpart->getKey(),
            ...McpConversationSerializer::page($page, $viewer),
        ]);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Messages per page' => ConversationMessages::PER_PAGE];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'member_id' => $schema->integer()->min(1)->required()
                ->description('The other member, as list-conversations or list-members reports it in memberId.'),
            'mode' => $schema->string()->enum(self::MODES)->default('latest')
                ->description('latest: the newest page. before: the page ending just before cursor. after: what has arrived since cursor. around: the '.ConversationMessages::CONTEXT.' messages up to and with message_id, and a page of those after it.'),
            'cursor' => $schema->string()
                ->description('A cursor from an earlier page of this conversation — previousCursor for mode=before, nextCursor for mode=after. Opaque: never build one.'),
            'message_id' => $schema->integer()->min(1)->description('For mode=around alone, which it means when mode is left out: a message of this conversation, by the id search or a notification gave.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'memberId' => $schema->integer()->required(),
            ...McpConversationSerializer::pageSchema($schema),
        ];
    }
}
