<?php

declare(strict_types=1);

namespace App\Http\Requests\GroupTodo;

use App\Features\GroupTodo\GroupTodoAccess;
use App\Features\GroupTodo\TodoRules;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;

/** The order of a group's lists, or of the to-dos on one list or of a member's own. */
class TodoOrderRequest extends FormRequest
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
        return [
            'ids' => ['required', 'array', 'list', 'max:'.TodoRules::MOST_OPEN],
            'ids.*' => ['integer', 'min:1', 'distinct'],
        ];
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_map(intval(...), $this->validated('ids'));
    }
}
