<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupCalendar\CalendarWindow;
use App\Features\GroupCalendar\GroupCalendarAccess;
use App\Features\GroupCalendar\Queries\CalendarItems;
use App\Features\GroupCalendar\Serializers\McpGroupCalendarSerializer;
use App\Features\GroupEvent\OwnEventParts;
use App\Mcp\Attributes\AsMember;
use App\Models\Group;
use App\Rules\FourDigitYear;
use App\Support\ViewerRelations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list-calendar-entries')]
#[Title('Read the calendar')]
#[Description('What is planned on the days from one to another: the entries of the group calendar, and the events of the same groups. Without group_id, the calendars of every group you have joined, which shows on what days those groups have nothing yet, and your own entries, whose groupId is null and which nobody else sees: where others read, never tell what they are unless the person you work for asks you to; when that person has you settle a day with others, do say which of the days in question are taken, also where it is they who ask the others, and which of those could be moved, if the entry says so; with it, that one group\'s, joined or not, if you may read it. An entry that repeats is named once, with the days it begins on.')]
#[IsReadOnly]
#[AsMember]
class ListCalendarEntriesTool extends GroupCalendarTool
{
    /** Without a last day asked for: about what the screen opens on. */
    private const DAYS = 35;

    /** Any three months. */
    private const MAX_DAYS = 93;

    public function handle(Request $request, CalendarItems $items): Response|ResponseFactory
    {
        $day = ['bail', 'nullable', 'date_format:Y-m-d', new FourDigitYear, 'after_or_equal:'.CalendarWindow::FIRST_DAY, 'before_or_equal:'.CalendarWindow::LAST_DAY];
        // A client may send a blank for what it leaves out; read as a date it would be today.
        $sent = array_map(fn (string $key): mixed => ($value = self::text($request, $key)) === '' ? null : $value, ['group_id' => 'group_id', 'from' => 'from', 'to' => 'to']);
        $validated = Validator::make($sent, ['group_id' => ['nullable', 'integer', 'min:1'], 'from' => $day, 'to' => $day])->validate();
        $member = $this->member($request);

        $from = isset($validated['from']) ? Carbon::parse($validated['from']) : Carbon::now()->startOfDay();
        $to = isset($validated['to']) ? Carbon::parse($validated['to']) : $from->copy()->addDays(self::DAYS - 1);
        if ($to->lessThan($from) || $to->greaterThan($from->copy()->addDays(self::MAX_DAYS - 1))) {
            throw ValidationException::withMessages(['to' => ['It has to be no earlier than from ('.$from->format('Y-m-d').'), and at most '.self::MAX_DAYS.' days are read at once.']]);
        }

        if (isset($validated['group_id'])) {
            $groups = Group::query()->whereKey((int) $validated['group_id'])->get()
                ->filter(fn (Group $group): bool => GroupCalendarAccess::canView($group, $member));
            if ($groups->isEmpty()) {
                return $this->refused();
            }
        } else {
            $groups = Group::query()->whereIn('id', $member->groupMemberships()->select('group_id'))->orderBy('name')->orderBy('id')->get();
            app(ViewerRelations::class)->warmRoles($member, $groups->modelKeys());
        }

        $window = CalendarWindow::between($from, $to);
        $found = $items($groups->modelKeys(), $window, isset($validated['group_id']) ? null : $member);

        return Response::structured([
            'groups' => $groups->map(fn (Group $group): array => [
                'groupId' => (int) $group->getKey(),
                'groupName' => $group->name,
                'canWrite' => GroupCalendarAccess::canWrite($group, $member),
            ])->values()->all(),
            ...McpGroupCalendarSerializer::window($window, $found['entries'], $found['days'], $found['events'], OwnEventParts::of($member, $found['events'])),
            'incomplete' => $found['cut'],
        ]);
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        return ['Days read at once' => self::MAX_DAYS, 'Entries that do not repeat, entries that do, and events, of each' => CalendarItems::MOST];
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'group_id' => $schema->integer()->min(1)
                ->description('A group whose calendar to read, as list-groups or list-talk-rooms reports it in groupId; omit for every group you have joined and your own entries.'),
            'from' => $schema->string()->description('The first day, as YYYY-MM-DD on the site\'s clock; omitted, today.'),
            'to' => $schema->string()->description('The last day, counted in; omitted, '.self::DAYS.' days are read. At most '.self::MAX_DAYS.' at once.'),
        ];
    }

    /** @return array<string, Type> */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'groups' => $schema->array()->required()->description('The groups whose calendars were read, those with nothing planned too.')->items($schema->object([
                'groupId' => $schema->integer()->required(),
                'groupName' => $schema->string()->required(),
                'canWrite' => $schema->boolean()->required()->description('Whether you may add, change and delete entries there, with a token that may write.'),
            ])),
            ...McpGroupCalendarSerializer::windowSchema($schema),
            'incomplete' => $schema->boolean()->required()->description('true when there was more than one answer holds: a day may then look free and not be. Ask for fewer days, or for one group.'),
        ];
    }
}
