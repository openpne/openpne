<?php

declare(strict_types=1);

namespace App\Admin\Items;

/** Items of one {@see ItemsScreen} that are ordered among themselves. */
final readonly class ItemGroup
{
    /** @param  string|null  $title  null where the screen has one group */
    public function __construct(public string $key = '', public ?string $title = null, public ?string $note = null) {}
}
