<?php

namespace App\Features\Member\Actions;

/** What ForceChangeMemberEmail answers. */
final readonly class MemberEmailChange
{
    /** @param  string  $oldEmail  read under the lock that replaced it; '' when nothing changed or there was none */
    public function __construct(public MemberEmailResult $result, public string $oldEmail = '') {}
}
