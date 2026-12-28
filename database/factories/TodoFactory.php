<?php

namespace Database\Factories;

use App\Models\Member;
use App\Models\Todo;
use App\Models\TodoList;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Todo>
 */
class TodoFactory extends Factory
{
    public function definition(): array
    {
        return [
            'todo_list_id' => TodoList::factory(),
            'member_id' => Member::factory(),
            'title' => fake()->sentence(3),
        ];
    }

    public function ownOf(Member $member): static
    {
        return $this->state(['todo_list_id' => null, 'owner_id' => $member->getKey(), 'member_id' => $member->getKey()]);
    }
}
