<?php

declare(strict_types=1);

namespace App\Http\Requests\GroupTodo;

use App\Features\GroupTodo\Data\TodoData;
use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\GroupTodoController;
use App\Features\GroupTodo\TodoInput;
use App\Models\Group;
use App\Models\Member;
use App\Models\Todo;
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
        $rules = TodoInput::rules();

        return [
            ...$rules,
            // A change sends the fields changed: the rest may be another member's since the form was opened.
            'title' => [...$this->found === null ? [] : ['sometimes'], ...$rules['title']],
            'list' => [$this->route('group') instanceof Group && $this->route('message') === null ? 'required' : 'nullable', 'integer', 'min:1'],
        ];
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
            ...TodoInput::labels(),
            'list' => __('List'),
        ];
    }

    public function todo(): TodoData
    {
        return TodoInput::data($this->validated());
    }

    /** The to-do as it is now, with what was sent put over it. */
    public function over(Todo $now): TodoData
    {
        return TodoInput::over($now, $this->validated());
    }
}
