<?php

namespace Database\Factories;

use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\Member;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GroupCalendarEntry>
 */
class GroupCalendarEntryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'group_id' => Group::factory(),
            'member_id' => Member::factory(),
            'title' => fake()->sentence(3),
            'start_date' => now()->startOfDay(),
            'end_date' => fn (array $attributes) => $attributes['start_date'],
        ];
    }
}
