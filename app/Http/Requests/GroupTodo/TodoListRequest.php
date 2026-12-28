<?php

declare(strict_types=1);

namespace App\Http\Requests\GroupTodo;

use App\Features\GroupTodo\GroupTodoAccess;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Foundation\Http\FormRequest;

/** A list of a group's to-dos, new or changed. */
class TodoListRequest extends FormRequest
{
    public function authorize(): bool
    {
        $group = $this->route('group');
        $viewer = $this->user();
        abort_unless($group instanceof Group && $viewer instanceof Member && GroupTodoAccess::canUse($group, $viewer), 404);

        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:60'],
            'plain' => ['boolean'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['name' => __('Name of the list')];
    }
}
