<?php

namespace Database\Factories;

use App\Features\Reactions\ReactionColor;
use App\Features\Reactions\ReactionKind;
use App\Models\File;
use App\Models\SiteReaction;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SiteReaction> */
class SiteReactionFactory extends Factory
{
    protected $model = SiteReaction::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'kind' => ReactionKind::Word,
            'name' => $this->faker->unique()->lexify('??????'),
            'color' => ReactionColor::Blue,
            'sort_order' => 1000,
        ];
    }

    public function picture(): static
    {
        return $this->state([
            'kind' => ReactionKind::Picture,
            'color' => null,
            'file_id' => File::factory()->state(['type' => 'image/png']),
        ])->afterCreating(fn (SiteReaction $reaction) => $reaction->file()->update([
            'related_entity_type' => 'siteReaction',
            'related_entity_id' => $reaction->getKey(),
        ]));
    }
}
