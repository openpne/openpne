<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Notifications\Queries\CountUnreadNotifications;
use App\Features\Notifications\Queries\VisibleNotifications;
use App\Features\Notifications\Serializers\McpNotificationSerializer;
use App\Mcp\Attributes\AsMember;
use App\Support\Stream\StreamCursor;
use App\Support\Stream\StreamQuery;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-notifications')]
#[Title('List your notifications')]
#[Description('What the site has told you, the newest first: comments, replies, mentions, reactions, new posts, requests. Reading them here marks none as read; mark-notifications-read does. Follow one with the tool that reads what about names, by aboutId.')]
#[IsReadOnly]
#[AsMember]
class ListNotificationsTool extends NotificationTool
{
    protected const REFUSED = 'That cursor does not read: list again without one.';

    private const PAGE = 30;

    public function handle(Request $request, CountUnreadNotifications $unread): Response|ResponseFactory
    {
        $validated = $request->validate([
            'unread_only' => ['sometimes', 'nullable', 'boolean'],
            'before' => ['sometimes', 'nullable', 'string'],
        ]);
        $member = $this->member($request);

        $before = null;
        if (isset($validated['before'])) {
            // Refused rather than read as the head, which would hand the same page out forever.
            $before = StreamCursor::tryParse($validated['before']);
            if ($before === null || is_int($before->id)) {
                return $this->refused();
            }
        }

        $rows = ($validated['unread_only'] ?? false) ? $member->unreadNotifications() : $member->notifications();
        $page = StreamQuery::older(VisibleNotifications::apply($rows, self::leftOut()), $before, self::PAGE);

        // The sentences are the member's to read, in the language of their screens; this endpoint has no session to set it.
        $answer = $this->inLanguageOf($member, fn (): array => McpNotificationSerializer::page($page, $unread($member, self::leftOut()), $member));

        return Response::structured($answer);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Notifications per page' => self::PAGE];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'unread_only' => $schema->boolean()->default(false)->description('Leave out those already read.'),
            'before' => $schema->string()->description('The olderCursor of an earlier answer, to read the '.self::PAGE.' before it; omit for the newest.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return McpNotificationSerializer::schema($schema);
    }
}
