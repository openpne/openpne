<?php

namespace Database\Factories;

use App\Models\GroupCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GroupCategory>
 */
class GroupCategoryFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->word(),
            'is_allow_member_group' => true,
            'sort_order' => fake()->numberBetween(1, 100),
        ];
    }

    public function adminOnly(): static
    {
        return $this->state(['is_allow_member_group' => false]);
    }
}
