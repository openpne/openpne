<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupCalendar\Actions\ChangeCalendarDay;
use App\Features\GroupCalendar\Actions\UpdateCalendarEntry;
use App\Features\GroupCalendar\Data\CalendarEntryData;
use App\Features\GroupCalendar\Serializers\McpGroupCalendarSerializer;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Mcp\Tools\Concerns\TakesCalendarEntry;
use App\Models\GroupCalendarEntry;
use App\Rules\FourDigitYear;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('edit-calendar-entry')]
#[Title('Change a calendar entry')]
#[Description('Change an entry of a group\'s calendar, whoever added it: the calendar is the group\'s; or one of your own. It stays where it is: a group\'s does not become your own, nor the other way round. Send only what changes; the rest stays. Nobody is notified. Of an entry that repeats, all its days change, the past ones too, and a day taken out stays out where the new date or rhythm still comes to it. To change or move a single one of them, send only_day; to go on otherwise from some day, give this one a repeats_until and add another.')]
#[IsIdempotent]
#[Writes]
#[Spends(MemberBudget::Posting)]
#[AsMember]
class EditCalendarEntryTool extends GroupCalendarTool
{
    use TakesCalendarEntry;

    public function handle(Request $request, UpdateCalendarEntry $update, ChangeCalendarDay $changeDay): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        $entry = self::writable($member, self::entryId($request));
        if ($entry === null) {
            return $this->refused();
        }

        $sent = self::sentFields($request, ['entry_id', 'only_day']);
        if ($sent === []) {
            return Response::error('Nothing to change was sent.');
        }

        $onlyDay = self::text($request, 'only_day');
        $onlyDay = $onlyDay === '' ? null : Validator::make(['only_day' => $onlyDay], ['only_day' => ['bail', 'nullable', 'date_format:Y-m-d', new FourDigitYear]])->validate()['only_day'];
        if ($onlyDay !== null && array_intersect_key($sent, ['repeats' => true, 'until' => true]) !== []) {
            return Response::error('A single day does not repeat: send only_day without repeats and repeats_until.');
        }

        // From the entry under the lock: another change may have moved what this one is measured against.
        $data = fn (GroupCalendarEntry $now): CalendarEntryData => self::changedEntry($now, $sent);
        $changed = $onlyDay === null ? $update($member, $entry, $data) : $changeDay($member, $entry, Carbon::parse($onlyDay), $data);

        return $changed === null ? $this->refused() : Response::structured(['entry' => McpGroupCalendarSerializer::entry($changed)]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'entry_id' => $schema->integer()->min(1)->required()->description('The entry, as list-calendar-entries reports it in entryId.'),
            'only_day' => $schema->string()->description('Of an entry that repeats, the one day to change, as YYYY-MM-DD: one of its days in list-calendar-entries. The day is taken out and becomes an entry of its own with a new entryId, which is what is answered; the other days stay. Omitted, all days change.'),
            ...self::entryArguments($schema, creating: false),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return ['entry' => McpGroupCalendarSerializer::entrySchema($schema)->required()];
    }
}
