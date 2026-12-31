<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\CivilDate;
use App\Models\Concerns\StoresTimesInUtc;
use Database\Factories\TodoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something to be done: of a list of a group, or one member's own, which nobody else sees (docs/internals/group-todo.md).
 *
 * @property int|null $todo_list_id null where it is a member's own
 * @property int|null $owner_id whose own it is, null where it is a group's
 * @property int|null $assignee_id who does it, null while that is open
 * @property Carbon|null $due_date the last day for it
 * @property Carbon|null $done_at
 * @property bool $is_starred to be done before the others; everyone who sees the to-do sees it
 * @property int $position in the order its list was given, 0 for one added since
 * @property int|null $group_message_id the talk message it was made from
 */
#[Fillable(['todo_list_id', 'owner_id', 'member_id', 'assignee_id', 'done_by_id', 'title', 'note', 'due_date', 'done_at', 'group_message_id', 'is_starred', 'position'])]
class Todo extends Model
{
    /** @use HasFactory<TodoFactory> */
    use HasFactory;

    use StoresTimesInUtc;

    /** As the database has it, for one just made. */
    protected $attributes = ['is_starred' => false, 'position' => 0];

    protected function casts(): array
    {
        return [
            'due_date' => CivilDate::class,
            'done_at' => 'datetime',
            'is_starred' => 'boolean',
            'position' => 'integer',
        ];
    }

    /** @return BelongsTo<TodoList, $this> none where it is a member's own */
    public function list(): BelongsTo
    {
        return $this->belongsTo(TodoList::class, 'todo_list_id');
    }

    /** @return BelongsTo<Member, $this> who wrote it, or null once they have withdrawn */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /** @return BelongsTo<Member, $this> */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'assignee_id');
    }

    /** @return BelongsTo<Member, $this> who ticked it, or null once they have withdrawn */
    public function doneBy(): BelongsTo
    {
        return $this->belongsTo(Member::class, 'done_by_id');
    }
}
