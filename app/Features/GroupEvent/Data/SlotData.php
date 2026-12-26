<?php

declare(strict_types=1);

namespace App\Features\GroupEvent\Data;

use Illuminate\Support\Str;

/** One slot as the event form sends it; without an id, or with one the event does not have, a new one. */
final readonly class SlotData
{
    public function __construct(public ?int $id, public string $name, public ?int $capacity) {}

    /**
     * @param  list<array{id?: int|string|null, name: string, capacity?: int|string|null}>  $rows  validated
     * @return list<self>
     */
    public static function listOf(array $rows): array
    {
        return array_map(static fn (array $row): self => new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            name: Str::trim($row['name']),
            capacity: isset($row['capacity']) && $row['capacity'] !== '' ? (int) $row['capacity'] : null,
        ), array_values($rows));
    }
}
