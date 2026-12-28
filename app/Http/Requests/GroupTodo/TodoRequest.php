<?php

declare(strict_types=1);

namespace App\Http\Requests\GroupTodo;

use App\Features\GroupCalendar\CalendarWindow;
use App\Features\GroupTodo\Data\TodoData;
use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\GroupTodoController;
use App\Models\Group;
use App\Models\Member;
use App\Models\Todo;
use App\Rules\FourDigitYear;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/** One to-do, new or changed. */
class TodoRequest extends FormRequest
{
    private ?Todo $found = null;

    /** Before validation, whose answer would tell someone who may not write here that they reached a form. */
    public function authorize(): bool
    {
        $viewer = $this->user();
        assert($viewer instanceof Member);
        if ($this->route('todo') !== null) {
            $this->found = GroupTodoController::usable((int) $this->route('todo'), $viewer)
                ?? throw ValidationException::withMessages(['title' => __('This to-do has been deleted.')]);

            return true;
        }
        $group = $this->route('group');
        abort_unless($group instanceof Group ? GroupTodoAccess::canUse($group, $viewer) : GroupTodoAccess::canKeepOwn($viewer), 404);

        return true;
    }

    /** The one to change, which the member may. */
    public function target(): Todo
    {
        assert($this->found !== null);

        return $this->found;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // A change sends the fields changed: the rest may be another member's since the form was opened.
            'title' => [...$this->found === null ? [] : ['sometimes'], ...self::titleRules()],
            'note' => self::noteRules(),
            'due' => self::dueRules(),
            'assignee' => ['nullable', 'integer', 'min:1'],
            'list' => [$this->route('group') instanceof Group && $this->route('message') === null ? 'required' : 'nullable', 'integer', 'min:1'],
        ];
    }

    /** @return list<string> */
    public static function titleRules(): array
    {
        return ['required', 'string', 'max:200'];
    }

    /** @return list<string> */
    public static function noteRules(): array
    {
        return ['nullable', 'string', 'max:2000'];
    }

    /** @return list<mixed> */
    public static function dueRules(): array
    {
        return ['bail', 'nullable', 'date_format:Y-m-d', new FourDigitYear, 'after_or_equal:'.CalendarWindow::FIRST_DAY, 'before_or_equal:'.CalendarWindow::LAST_DAY];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['title.required' => __('Enter what is to be done.')];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'title' => __('What to do'),
            'note' => __('Note'),
            'due' => __('Due'),
            'assignee' => __('Assigned to'),
            'list' => __('List'),
        ];
    }

    public function todo(): TodoData
    {
        return self::todoOf($this->validated());
    }

    /** The to-do as it is now, with what was sent put over it. */
    public function over(Todo $now): TodoData
    {
        return self::changed($now, $this->validated());
    }

    /** @param  array<string, mixed>  $sent  the form's fields, as the rules let them through */
    public static function changed(Todo $now, array $sent): TodoData
    {
        return self::todoOf([...self::fields($now), ...$sent]);
    }

    /** @return array<string, mixed> */
    private static function fields(Todo $todo): array
    {
        return ['title' => $todo->title, 'note' => $todo->note, 'due' => $todo->due_date?->format('Y-m-d'), 'assignee' => $todo->assignee_id];
    }

    /** @param  array<string, mixed>  $sent  what the rules let through */
    public static function todoOf(array $sent): TodoData
    {
        return new TodoData(
            title: $sent['title'],
            note: $sent['note'] ?? null,
            due: $sent['due'] ?? null,
            assigneeId: isset($sent['assignee']) ? (int) $sent['assignee'] : null,
            listId: isset($sent['list']) ? (int) $sent['list'] : null,
        );
    }
}
