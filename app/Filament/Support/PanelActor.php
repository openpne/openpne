<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Models\Member;
use Filament\Facades\Filament;

final class PanelActor
{
    public static function current(): Member
    {
        $actor = Filament::auth()->user();
        assert($actor instanceof Member);

        return $actor;
    }
}
