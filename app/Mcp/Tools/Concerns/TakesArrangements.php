<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Concerns;

use App\Features\GroupEvent\EventSlots;
use App\Http\Requests\GroupEvent\StoreEventRequest;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

/** When, where and for how many an event is, by the names read-event gives them, under the event form's own rules. */
trait TakesArrangements
{
    /** The tool's argument => the form's field. */
    private const ARRANGEMENTS = [
        'date' => 'open_date', 'start_time' => 'open_time', 'date_note' => 'open_date_comment', 'place' => 'area',
        'application_deadline' => 'application_deadline', 'capacity' => 'capacity', 'waiting_list' => 'accepts_waiting',
    ];

    /**
     * Only what was sent, by the form's field names; null where the argument was, and '' for text.
     *
     * @param  array<string, mixed>  $fields  other fields of the form, already read
     * @param  list<string>  $optional  the fields that may be left out
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private static function arrangements(Request $request, StoreEventRequest $form, array $fields, array $optional): array
    {
        $sent = $request->only(array_keys(self::ARRANGEMENTS));

        foreach ($sent as $argument => $value) {
            $fields[self::ARRANGEMENTS[$argument]] = self::text($request, $argument);
        }
        // As the form reads a blank field: nothing there. The note and the place are stored as text and have no null.
        foreach (self::ARRANGEMENTS as $field) {
            if (array_key_exists($field, $fields) && in_array($fields[$field], ['', null], true)) {
                $fields[$field] = in_array($field, ['open_date_comment', 'area'], true) ? '' : null;
            }
        }

        // Null, as some clients fill what they leave out, is not the empty list that takes the slots away.
        if (($slots = $request->get('slots')) !== null) {
            $fields['slots'] = ! is_array($slots) ? $slots : array_map(static fn (mixed $slot): mixed => is_array($slot) ? [
                'id' => $slot['slot_id'] ?? null,
                ...array_diff_key($slot, ['slot_id' => 0]),
                // The form's fields come trimmed.
                ...(is_string($slot['name'] ?? null) ? ['name' => Str::trim($slot['name'])] : []),
            ] : $slot, $slots);
        }

        $rules = array_intersect_key($form->rules(), array_flip([...array_keys(EventSlots::rules()), 'name', 'body', 'format', ...array_values(self::ARRANGEMENTS)]));

        foreach ($optional as $field) {
            array_unshift($rules[$field], 'sometimes');
        }

        return Validator::make($fields, $rules, $form->messages(), $form->attributes())->validate();
    }

    /** @throws ValidationException */
    private static function refuseLateDeadline(string $date, ?string $deadline): void
    {
        if ($deadline !== null && $deadline > $date) {
            throw ValidationException::withMessages(['application_deadline' => [__('The application deadline must be on or before the open date.')]]);
        }
    }

    /** @return array<string, Type> */
    private static function arrangementArguments(JsonSchema $schema, bool $creating): array
    {
        $needed = fn (Type $type): Type => $creating ? $type->required() : $type;
        $clears = $creating ? '' : ' Null takes it away.';
        // Null is an answer only where there is something to take away.
        $clearable = fn (Type $type): Type => $creating ? $type : $type->nullable();

        return [
            'date' => $needed($schema->string())->description('The day it is held, as YYYY-MM-DD on the site\'s clock'.($creating ? '; today or later.' : '.')),
            'start_time' => $clearable($schema->string())->description('When it starts, as HH:MM on the site\'s clock.'.$clears),
            'date_note' => $schema->string()->description('What to say beside the date, such as when it ends.'),
            'place' => $clearable($schema->string())->description('Where it is held; left out while it is not decided.'.$clears),
            'application_deadline' => $clearable($schema->string())->description('The last day to join, as YYYY-MM-DD; today or later, and no later than the date.'.$clears),
            'capacity' => $clearable($schema->integer()->min(0))->description('How many may take part; without one there is no limit. Not with slots.'.$clears),
            'waiting_list' => $schema->boolean()->description('Whether members may wait for a place once the event, or a slot of it, is full'.($creating ? '; true when left out.' : '. With false nobody new goes on the list, and who waits already keeps the turn.')),
            'slots' => $schema->array()->items($schema->object([
                ...($creating ? [] : ['slot_id' => $schema->integer()->description('An existing slot, as read-event reports it, which keeps those in it; without one the slot is new.')]),
                'name' => $schema->string()->required()->description('The job or the time, at most '.EventSlots::NAME_MAX.' characters.'),
                'capacity' => $schema->integer()->min(0)->nullable()->description('How many may take part in it; without one there is no limit.'),
            ]))->max(EventSlots::MAX)->description('Splits the event into jobs or times that each take a number of people.'.($creating ? '' : ' Send the whole list, in order: a slot left out is removed, which is refused while somebody takes part in it, and one without a capacity has no limit. Those taking part are not told. An empty list takes them all away.')),
        ];
    }
}
