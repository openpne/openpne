<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupCalendar\Actions\SkipCalendarDay;
use App\Features\GroupCalendar\Serializers\McpGroupCalendarSerializer;
use App\Mcp\Attributes\AsMember;
use App\Mcp\Attributes\Spends;
use App\Mcp\Attributes\Writes;
use App\Rules\FourDigitYear;
use App\Support\MemberBudget;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Carbon;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('skip-calendar-day')]
#[Title('Take one day out of a repeating entry')]
#[Description('Take one day out of an entry that repeats, of a group\'s calendar or your own, as when practice is off for once; the other days stay. To move or change that day instead, use edit-calendar-entry with only_day. It cannot be put back, only added again as an entry of its own. Where it was the last day left, the entry is deleted.')]
#[IsIdempotent]
#[Writes]
#[Spends(MemberBudget::Posting)]
#[AsMember]
class SkipCalendarDayTool extends GroupCalendarTool
{
    public function handle(Request $request, SkipCalendarDay $skip): Response|ResponseFactory
    {
        $member = $this->member($request);

        if (($refused = $this->refuseMissingWrite($member)) !== null) {
            return $refused;
        }

        $id = self::entryId($request);
        $day = $request->validate(['day' => ['bail', 'required', 'date_format:Y-m-d', new FourDigitYear]])['day'];
        $entry = self::writable($member, $id);
        $now = $entry === null ? null : $skip($member, $entry, Carbon::parse($day));

        return match (true) {
            $now === null => $this->refused(),
            $now->repeats === null => Response::error('This entry does not repeat: change it with edit-calendar-entry, or delete it.'),
            in_array($day, $now->skipped_days ?? [], true) => Response::structured(['deleted' => ! $now->exists, 'entry' => McpGroupCalendarSerializer::entry($now)]),
            default => Response::error('It does not begin on that day. list-calendar-entries has its days.'),
        };
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'entry_id' => $schema->integer()->min(1)->required()->description('The entry, as list-calendar-entries reports it in entryId.'),
            'day' => $schema->string()->required()->description('The day to take out, as YYYY-MM-DD: one of its days in list-calendar-entries.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'deleted' => $schema->boolean()->required()->description('true where it was the last day left and the entry went with it.'),
            'entry' => McpGroupCalendarSerializer::entrySchema($schema)->required(),
        ];
    }
}
