<?php

namespace App\Features\Member\Actions;

/** What a change of address from the command line did, or why it wrote nothing. */
enum MemberEmailResult
{
    case Changed;
    case AlreadyTheirs;
    case AddressInUse;
    case MemberGone;
    case AiAccount;
    case Withdrawing;
}
