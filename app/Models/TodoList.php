<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\StoresTimesInUtc;
use Database\Factories\TodoListFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A list of a group's to-dos (docs/internals/group-todo.md).
 *
 * @property bool $is_plain lines to tick alone, as of shopping: an assignee and a day are neither asked for nor shown
 */
#[Fillable(['group_id', 'name', 'is_plain', 'position'])]
class TodoList extends Model
{
    /** @use HasFactory<TodoListFactory> */
    use HasFactory;

    use StoresTimesInUtc;

    protected function casts(): array
    {
        return ['is_plain' => 'boolean', 'position' => 'integer'];
    }

    /** @return BelongsTo<Group, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /** @return HasMany<Todo, $this> */
    public function todos(): HasMany
    {
        return $this->hasMany(Todo::class);
    }

    /** @return HasMany<Todo, $this> */
    public function latestDone(): HasMany
    {
        return $this->todos()->whereNotNull('done_at')->orderByDesc('done_at')->orderByDesc('id');
    }
}
