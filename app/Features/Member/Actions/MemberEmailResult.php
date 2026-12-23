<?php

namespace App\Features\Member\Actions;

/** What ForceChangeMemberEmail did, or why it wrote nothing. */
enum MemberEmailResult
{
    case Changed;
    case AlreadyTheirs;
    case AddressInUse;
    case MemberGone;
    case AiAccount;
    case Withdrawing;
}
