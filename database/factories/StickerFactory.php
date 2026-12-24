<?php

namespace Database\Factories;

use App\Models\File;
use App\Models\Sticker;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Sticker> */
class StickerFactory extends Factory
{
    protected $model = Sticker::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'name' => $this->faker->lexify('??????'),
            'file_id' => File::factory()->state(['type' => 'image/png']),
            'sort_order' => 1000,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(fn (Sticker $sticker) => $sticker->file()->update([
            'related_entity_type' => 'sticker',
            'related_entity_id' => $sticker->getKey(),
        ]));
    }
}
