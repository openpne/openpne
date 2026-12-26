<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupCalendar\Actions\UpdateCalendarEntry;
use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupCalendar\Serializers\McpGroupCalendarSerializer;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Mcp\Tools\Concerns\TakesCalendarEntry;
use App\Models\GroupCalendarEntry;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('edit-calendar-entry')]
#[Title('Change a calendar entry')]
#[Description('Change an entry of a group\'s calendar, whoever added it: the calendar is the group\'s. Send only what changes; the rest stays. Nobody is notified. Of an entry that repeats, all its days change, the past ones too, and a new date or rhythm brings back the days taken out. To move a single one of them, take that day out with skip-calendar-day and add an entry for the new day; to go on otherwise from some day, give this one a repeats_until and add another.')]
#[IsIdempotent]
#[Writes]
#[Spends(MemberBudget::Posting)]
#[AsMember]
class EditCalendarEntryTool extends GroupCalendarTool
{
    use TakesCalendarEntry;

    public function handle(Request $request, UpdateCalendarEntry $update): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        $entry = self::writable($member, self::entryId($request));
        if ($entry === null) {
            return $this->refused();
        }

        $sent = self::sentFields($request, ['entry_id']);
        if ($sent === []) {
            return Response::error('Nothing to change was sent.');
        }

        // From the entry under the lock: another change may have moved what this one is measured against.
        $changed = $update($member, $entry, fn (GroupCalendarEntry $now): CalendarEntryData => self::changedEntry($now, $sent));

        return $changed === null ? $this->refused() : Response::structured(['entry' => McpGroupCalendarSerializer::entry($changed)]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'entry_id' => $schema->integer()->min(1)->required()->description('The entry, as list-calendar-entries reports it in entryId.'),
            ...self::entryArguments($schema, creating: false),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['entry' => McpGroupCalendarSerializer::entrySchema($schema)->required()];
    }
}
