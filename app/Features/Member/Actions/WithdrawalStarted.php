<?php

namespace App\Features\Member\Actions;

use RuntimeException;

/** A member's own withdrawal starts once; one that stopped part-way is finished from the admin panel. */
class WithdrawalStarted extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This member\'s withdrawal has already started.');
    }
}
