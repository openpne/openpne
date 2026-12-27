<?php

declare(strict_types=1);

namespace App\Admin\Operations;

use App\Models\Member;
use Illuminate\Support\Facades\Auth;

final class PanelActor
{
    public static function current(): Member
    {
        $actor = Auth::guard('member')->user();
        assert($actor instanceof Member);

        return $actor;
    }
}
