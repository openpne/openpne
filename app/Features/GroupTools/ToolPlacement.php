<?php

declare(strict_types=1);

namespace App\Features\GroupTools;

/** Who may place a tool in a group. Nobody also puts away the ones placed before, without deleting them. */
enum ToolPlacement: int
{
    case Members = 1;

    case Managers = 2;

    case Nobody = 3;

    /** Never pass the raw int to the frontend. */
    public function slug(): string
    {
        return match ($this) {
            self::Members => 'members',
            self::Managers => 'managers',
            self::Nobody => 'nobody',
        };
    }

    public static function fromSlug(string $slug): self
    {
        foreach (self::cases() as $case) {
            if ($case->slug() === $slug) {
                return $case;
            }
        }

        throw new \ValueError("Unknown ToolPlacement slug [{$slug}].");
    }

    public function label(): string
    {
        return match ($this) {
            self::Members => 'Every member of the %community%',
            self::Managers => 'The administrator and sub-administrators',
            self::Nobody => 'Do not use mini apps',
        };
    }
}
