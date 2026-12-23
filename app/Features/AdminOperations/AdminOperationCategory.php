<?php

declare(strict_types=1);

namespace App\Features\AdminOperations;

enum AdminOperationCategory: string
{
    case Members = 'members';
    case Content = 'content';
    case Settings = 'settings';

    public function label(): string
    {
        return match ($this) {
            self::Members => __('Members'),
            self::Content => __('Content'),
            self::Settings => __('Settings'),
        };
    }

    /** @return list<string> the stored values of the operations in this category */
    public function operations(): array
    {
        return array_values(array_map(
            static fn (AdminOperationType $type): string => $type->value,
            array_filter(AdminOperationType::cases(), fn (AdminOperationType $type): bool => $type->category() === $this),
        ));
    }
}
