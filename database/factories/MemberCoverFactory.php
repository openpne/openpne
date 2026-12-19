<?php

namespace Database\Factories;

use App\Models\File;
use App\Models\Member;
use App\Models\MemberCover;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MemberCover>
 */
class MemberCoverFactory extends Factory
{
    protected $model = MemberCover::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => Member::factory(),
            'file_id' => fn (array $attributes) => File::factory()->create([
                'related_entity_type' => 'member',
                'related_entity_id' => $attributes['member_id'],
            ])->getKey(),
        ];
    }
}
