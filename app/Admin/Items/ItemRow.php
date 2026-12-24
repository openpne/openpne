<?php

declare(strict_types=1);

namespace App\Admin\Items;

/** One item in the list of an {@see ItemsScreen}. */
final readonly class ItemRow
{
    /**
     * @param  list<string|null>  $lines  smaller, under the name
     * @param  list<string|null>  $marks  what is set on it
     * @param  string|null  $problem  why members do not see it
     * @param  bool|null  $enabled  null where it cannot be switched off
     * @param  array<string, mixed>  $extra  for the page's own drawing of the row (resources/js/admin/pages/items.tsx)
     */
    public function __construct(
        public string $name,
        private array $lines = [],
        private array $marks = [],
        private ?string $problem = null,
        private ?bool $enabled = null,
        private bool $deletable = true,
        private array $extra = [],
    ) {}

    /** @return array<string, mixed> */
    public function toProps(int $id): array
    {
        return [
            'id' => $id,
            'name' => $this->name,
            'lines' => array_values(array_filter($this->lines)),
            'marks' => array_values(array_filter($this->marks)),
            'problem' => $this->problem,
            'enabled' => $this->enabled,
            'deletable' => $this->deletable,
            ...$this->extra,
        ];
    }
}
