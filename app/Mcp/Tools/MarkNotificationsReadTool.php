<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\Notifications\Actions\MarkNotificationsRead;
use App\Features\Notifications\NotificationTarget;
use App\Features\Notifications\Queries\CountUnreadNotifications;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Writes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('mark-notifications-read')]
#[Title('Mark notifications as read')]
#[Description('Mark some of your notifications as read, or all but those about the security of the account, which are the member\'s to see. It cannot be undone, and the member then no longer sees them as new, so mark what they have been told of or have asked you to clear. The messages and posts themselves are not marked.')]
#[IsIdempotent]
#[IsDestructive(false)]
#[Writes]
#[AsMember]
class MarkNotificationsReadTool extends NotificationTool
{
    private const MAX_IDS = 100;

    public function handle(Request $request, MarkNotificationsRead $mark, CountUnreadNotifications $unread): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        /** @var array{notification_ids?: list<string>|null, all?: bool|null} $validated */
        $validated = $request->validate([
            'notification_ids' => ['sometimes', 'nullable', 'array', 'list', 'max:'.self::MAX_IDS],
            'notification_ids.*' => ['required', 'string', 'uuid'],
            'all' => ['sometimes', 'nullable', 'boolean'],
        ]);
        $ids = $validated['notification_ids'] ?? [];
        $all = (bool) ($validated['all'] ?? false);

        // Neither is not taken for all: a client that lost its list would clear the member's.
        if ($all === ($ids !== [])) {
            return Response::error('Name the notifications in notification_ids, or, to mark all of them, send all as true and no ids.');
        }

        // Where no mail is sent such a row is all that tells of a stolen account.
        $kept = NotificationTarget::accountSecurity()->classes();
        $mark($member, $all ? null : $ids, [...self::leftOut(), ...$kept]);

        return Response::structured(['unreadCount' => $unread($member, self::leftOut())]);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Notifications per call, by id' => self::MAX_IDS];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'notification_ids' => $schema->array()->items($schema->string())
                ->description('The notificationId of each, at most '.self::MAX_IDS.', as list-notifications reports them; not with all. One that is not yours, or is about the security of the account, is passed over.'),
            'all' => $schema->boolean()->description('true for all of them, those you have not listed too.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['unreadCount' => $schema->integer()->required()->description('How many are still unread.')];
    }
}
