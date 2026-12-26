<?php

declare(strict_types=1);

namespace Tests\Support;

/** The SQLite file that MigratesFromACopy copies. Here because a trait has its statics once for each class that uses it. */
final class MigratedDatabase
{
    public static ?string $file = null;
}
