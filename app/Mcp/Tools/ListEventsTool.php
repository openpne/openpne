<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupEvent\EventWaitingList;
use App\Features\GroupEvent\GroupEventAccess;
use App\Features\GroupEvent\Queries\ListGroupEvents;
use App\Features\GroupEvent\Queries\ListJoinedGroupEvents;
use App\Features\GroupEvent\Queries\UpcomingGroupEvents;
use App\Features\GroupEvent\Serializers\McpGroupEventSerializer;
use App\Mcp\Card\CardNote;
use App\Mcp\Card\PostCard;
use App\Models\Group;
use App\Models\GroupEvent;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\RendersApp;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-events')]
#[Title('List events')]
#[Description('Group events, with when and where each is held, its deadline, how many take part and whether you do (participating). Without group_id, the events of every group you have joined and of no other; with it, that one group\'s, joined or not, if you may read them (list-groups says which). sort=upcoming, the default, gives the events that are not over yet, the soonest first. sort=active gives past ones too, the most recently active first, as the site lists them: bumpedAt is the time of the latest comment, or of the event itself while it has none. One page at a time.')]
#[IsReadOnly]
#[RendersApp(PostCard::class)]
class ListEventsTool extends GroupEventTool
{
    private const SORTS = ['upcoming', 'active'];

    public function handle(Request $request, UpcomingGroupEvents $upcoming, ListGroupEvents $board, ListJoinedGroupEvents $joined): Response|ResponseFactory
    {
        $validated = $request->validate([
            'group_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'sort' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', self::SORTS)],
            'page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.McpGroupEventSerializer::MAX_PAGE],
        ]);
        $member = $this->member($request);
        // Resolved here: a null page sends paginate() to the HTTP request's own page input.
        $page = (int) ($validated['page'] ?? 1);

        $group = null;
        if (isset($validated['group_id'])) {
            $group = Group::query()->find((int) $validated['group_id']);
            if ($group === null || ! GroupEventAccess::canViewBoard($group, $member)) {
                return $this->refused();
            }
        }

        $events = match (true) {
            ($validated['sort'] ?? 'upcoming') === 'upcoming' => $upcoming($member, $group, $page),
            $group !== null => $board($group, page: $page),
            default => $joined($member, page: $page),
        };
        $rows = $events->getCollection()->loadMissing(['member', 'group']);
        // The joined list, the web's own, counts the comments alone.
        $rows->first()?->participants_count === null && $rows->loadCount(GroupEvent::HEADS);

        $rows->loadExists(['slots', 'participants as participating' => fn ($query) => $query->whereKey($member->getKey())]);
        $waitedFor = EventWaitingList::waitedForBy($member, $rows);
        $rows->each(fn (GroupEvent $event) => $event->setAttribute('waiting', in_array($event->getKey(), $waitedFor, true)));

        return Response::structured(McpGroupEventSerializer::events($events))->withMeta(CardNote::forEvents($member, $rows));
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return [
            'Events per page, with sort=upcoming' => UpcomingGroupEvents::PER_PAGE,
            'Events per page, with sort=active and without group_id' => ListJoinedGroupEvents::PER_PAGE,
            'Events per page, with sort=active and group_id' => ListGroupEvents::PER_PAGE,
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)
                ->description('A group whose events to list, as list-talk-rooms or an earlier answer reports it in groupId; omit for every group you have joined.'),
            'sort' => $schema->string()->enum(self::SORTS)->default('upcoming')
                ->description('upcoming: not over yet, the soonest first. active: past ones too, the most recently active first.'),
            'page' => $schema->integer()->min(1)->max(McpGroupEventSerializer::MAX_PAGE)->default(1)
                ->description('The page to read; ask for the next one while hasMore is true.'),
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return McpGroupEventSerializer::eventsSchema($schema);
    }
}
