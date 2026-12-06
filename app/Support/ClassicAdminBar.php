<?php

declare(strict_types=1);

namespace App\Support;

/** Whether an administrator's Classic pages carry the administrator's bar. */
enum ClassicAdminBar: string
{
    case Shown = 'shown';

    case Hidden = 'hidden';
}
