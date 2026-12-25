<?php

namespace Tests\Concerns;

use App\Auth\AdminEntry;
use App\Models\Member;

/**
 * The one way a test that is not about the administrator role itself becomes an administrator. Signed
 * in on the member guard and through the panel's entry, as the panel reads them.
 */
trait ActsAsAdmin
{
    protected function createAdmin(): Member
    {
        return Member::factory()->administrator()->create();
    }

    protected function actingAsAdmin(?Member $admin = null): static
    {
        $admin ??= $this->createAdmin();

        $this->logInMember($admin);
        AdminEntry::stamp($this->app['session.store'], $admin);

        return $this;
    }

    protected function signOutAdmin(): void
    {
        auth('member')->logout();
    }
}
