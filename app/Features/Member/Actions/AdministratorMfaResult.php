<?php

namespace App\Features\Member\Actions;

enum AdministratorMfaResult
{
    case Disabled;

    /** The member held no second factor by the time the lock was taken. */
    case NothingHeld;

    case OwnFactors;

    case ActorNotAdministrator;
}
