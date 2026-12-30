<?php

declare(strict_types=1);

namespace App\Http\Requests\GroupTodo;

use App\Features\GroupTodo\Data\ImportedTodo;
use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\TodoInput;
use App\Features\GroupTodo\TodoRules;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;

/** To-dos brought from another app, which the browser has read and the member has looked through. */
class ImportTodosRequest extends FormRequest
{
    public function authorize(): bool
    {
        $viewer = $this->user();
        $group = $this->route('group');
        abort_unless($viewer instanceof Member && ($group instanceof Group ? GroupTodoAccess::canUse($group, $viewer) : GroupTodoAccess::canKeepOwn($viewer)), 404);

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = TodoInput::rules();
        $ofGroup = $this->route('group') instanceof Group;

        return [
            'list' => ['nullable', 'integer', 'min:1'],
            // Of the list to make, where none is named.
            'name' => $ofGroup ? ['nullable', 'required_without:list', 'string', 'max:60'] : ['nullable'],
            'todos' => ['required', 'array', 'list', 'max:'.TodoRules::MOST_OPEN],
            'todos.*' => ['array'],
            'todos.*.title' => $rules['title'],
            'todos.*.note' => $rules['note'],
            'todos.*.due' => $rules['due'],
            'todos.*.done' => ['boolean'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => __('Name of the list'), 'todos' => __('To-dos'), 'todos.*.title' => __('What to do'), 'todos.*.note' => __('Note'), 'todos.*.due' => __('Due')];
    }

    /** @return list<ImportedTodo> */
    public function todos(): array
    {
        return array_map(
            static fn (array $one): ImportedTodo => new ImportedTodo($one['title'], $one['note'] ?? null, $one['due'] ?? null, (bool) ($one['done'] ?? false)),
            $this->validated('todos'),
        );
    }
}
