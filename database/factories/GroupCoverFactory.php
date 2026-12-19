<?php

namespace Database\Factories;

use App\Models\File;
use App\Models\Group;
use App\Models\GroupCover;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GroupCover>
 */
class GroupCoverFactory extends Factory
{
    protected $model = GroupCover::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'group_id' => Group::factory(),
            'file_id' => fn (array $attributes) => File::factory()->create([
                'related_entity_type' => 'group',
                'related_entity_id' => $attributes['group_id'],
            ])->getKey(),
        ];
    }
}
