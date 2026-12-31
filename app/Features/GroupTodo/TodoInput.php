<?php

declare(strict_types=1);

namespace App\Features\GroupTodo;

use App\Features\GroupCalendar\CalendarWindow;
use App\Features\GroupTodo\Data\TodoData;
use App\Models\Todo;
use App\Rules\FourDigitYear;
use App\Support\InputField;

/** What a to-do takes. The forms and the AI tools both read it here. */
final class TodoInput
{
    /** @return array<string, InputField> by the name the form sends */
    public static function fields(): array
    {
        return [
            'title' => new InputField('title', __('What to do'), ['required'], max: 200),
            'note' => new InputField('note', __('Note'), ['nullable'], max: 2000),
            'due' => new InputField('due_date', __('Due'), ['bail', 'nullable', 'date_format:Y-m-d', new FourDigitYear, 'after_or_equal:'.CalendarWindow::FIRST_DAY, 'before_or_equal:'.CalendarWindow::LAST_DAY]),
            'assignee' => new InputField('assignee_id', __('Assigned to'), ['nullable', 'integer', 'min:1']),
            'starred' => new InputField('is_starred', __('Star'), ['nullable', 'boolean']),
        ];
    }

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return array_map(fn (InputField $field): array => $field->rules(), self::fields());
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return array_map(fn (InputField $field): string => $field->label, self::fields());
    }

    /**
     * The to-do as it is now, with what was sent put over it.
     *
     * @param  array<string, mixed>  $valid  what the rules let through, and `list` where it moves
     */
    public static function over(Todo $now, array $valid): TodoData
    {
        return self::data([...array_map(fn (InputField $field): mixed => $field->of($now), self::fields()), ...$valid]);
    }

    /** @param  array<string, mixed>  $valid  what the rules let through */
    public static function data(array $valid): TodoData
    {
        return new TodoData(
            title: $valid['title'],
            note: $valid['note'] ?? null,
            due: $valid['due'] ?? null,
            assigneeId: isset($valid['assignee']) ? (int) $valid['assignee'] : null,
            listId: isset($valid['list']) ? (int) $valid['list'] : null,
            starred: (bool) ($valid['starred'] ?? false),
        );
    }
}
