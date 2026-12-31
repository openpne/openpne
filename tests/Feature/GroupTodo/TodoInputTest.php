<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTodo;

use App\Features\GroupTodo\TodoInput;
use App\Models\Todo;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class TodoInputTest extends TestCase
{
    /** A field forgotten on the way in would be saved as nothing, and an edit of another field would take it away. */
    public function test_every_field_is_kept_when_another_is_changed(): void
    {
        $sent = ['title' => 'Buy rice', 'note' => 'Two bags', 'due' => '2027-01-05', 'assignee' => 7, 'starred' => true];
        $this->assertSame(array_keys(TodoInput::fields()), array_keys($sent), 'Give the new field a value here.');

        $todo = new Todo;
        foreach (TodoInput::fields() as $name => $field) {
            $todo->setAttribute($field->column, $sent[$name]);
        }

        $this->assertEquals(TodoInput::data($sent), TodoInput::over($todo, []));
        $this->assertNotContains(null, array_diff_key(get_object_vars(TodoInput::over($todo, [])), ['listId' => 0]));
        $this->assertSame($sent, Validator::validate($sent, TodoInput::rules()));
    }
}
