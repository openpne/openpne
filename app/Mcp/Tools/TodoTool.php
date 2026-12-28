<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTodo\GroupTodoController;
use App\Models\Member;
use App\Models\Todo;
use App\Support\Feature;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

abstract class TodoTool extends McpTool
{
    protected const REFUSED = 'No such group, list, message or to-do — or it is not yours to read or change.';

    protected const NOT_KEPT = 'The list is plain and has neither days nor people, so those were not kept.';

    public function features(): array
    {
        return [Feature::GroupTodo];
    }

    /** One the member may use, as they may every one of a group they are in. */
    protected static function usable(Member $member, Request $request): ?Todo
    {
        return GroupTodoController::usable((int) $request->validate(['todo_id' => ['required', 'integer', 'min:1']])['todo_id'], $member);
    }

    /**
     * What is dropped in silence is reported as done: the answers say listId where the arguments say list_id.
     *
     * @param  array<array-key, mixed>  $sent
     * @param  list<string>  $known
     *
     * @throws ValidationException
     */
    protected static function refuseUnknown(array $sent, array $known, string $of = ''): void
    {
        $unknown = array_diff(array_keys($sent), $known);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['arguments' => ['No such argument'.$of.': '.implode(', ', $unknown).'. There are '.implode(', ', $known).'.']]);
        }
    }
}
