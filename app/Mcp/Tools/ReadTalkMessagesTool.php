<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTalk\GroupTalkCursor;
use App\Features\GroupTalk\Queries\GroupTalkMessages;
use App\Features\GroupTalk\Queries\ReplyReferences;
use App\Features\GroupTalk\Serializers\McpTalkSerializer;
use App\Features\Reactions\Queries\ReactionAggregates;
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

#[Name('read-talk-messages')]
#[Title('Read talk messages')]
#[Description('One page of a group talk room, oldest message first. Read the newest page, then walk back with mode=before or forward with mode=after, handing back a cursor the previous page returned. Each message carries its reactions: every emoji on it, how many members hold it, and whether you are one of them (always none while the site has reactions switched off). An author may rewrite a message later, and editedAt says when it was last changed (null when never). A poll in a message comes with its results so far. Neither a reaction, a vote nor an edit moves a cursor, so read the page again to see new ones.')]
#[IsReadOnly]
class ReadTalkMessagesTool extends TalkTool
{
    private const MODES = ['latest', 'before', 'after'];

    public function handle(Request $request, GroupTalkMessages $messages, ReplyReferences $replies, ReactionAggregates $reactions): Response|ResponseFactory
    {
        $validated = $request->validate([
            'group_id' => ['required', 'integer', 'min:1'],
            'mode' => ['sometimes', 'string', 'in:'.implode(',', self::MODES)],
            'cursor' => ['nullable', 'string', 'required_if:mode,before', 'required_if:mode,after'],
        ]);

        $member = $this->member($request);
        $group = $this->readableRoom($member, (int) $validated['group_id']);
        if ($group === null) {
            return $this->refused();
        }

        $mode = $validated['mode'] ?? 'latest';
        // A cursor the server did not hand out is refused rather than read as "no cursor" the way the
        // web surface reads one.
        $cursor = $mode === 'latest' ? null : GroupTalkCursor::tryParse($validated['cursor'] ?? null);
        if ($mode !== 'latest' && $cursor === null) {
            return $this->refused();
        }

        $page = match ($mode) {
            'before' => $messages->before($group, $cursor),
            'after' => $messages->after($group, $cursor),
            default => $messages->latest($group),
        };

        $chips = $reactions($member, GroupMessage::class, $page->messages->map(fn (GroupMessage $message): int => (int) $message->getKey())->values()->all());

        // No relations asked for: this wire reports the answered author as an id, which is a column of
        // the parent row.
        return Response::structured(McpTalkSerializer::page($page, $replies($group, $page->messages, with: []), $member, $chips));
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Messages per page' => GroupTalkMessages::PER_PAGE];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)->required()
                ->description('The room to read, as list-talk-rooms reports it in groupId, or list-groups for one you have not joined.'),
            'mode' => $schema->string()->enum(self::MODES)->default('latest')
                ->description('latest: the newest page. before: the page ending just before cursor. after: what has arrived since cursor.'),
            'cursor' => $schema->string()
                ->description('A cursor from an earlier page of this room — previousCursor for mode=before, nextCursor for mode=after. Required for both; ignored for latest. Opaque: never build one.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return McpTalkSerializer::pageSchema($schema);
    }
}
