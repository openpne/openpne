<?php

declare(strict_types=1);

namespace Tests\Feature\Group\Actions;

use App\Features\Group\Actions\CreateDefaultGroup;
use App\Models\Group;
use App\Models\Member;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

class CreateDefaultGroupLockTest extends TestCase
{
    use MigratesUpgradeTargetsOnce, OpensSecondConnection;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Two connections need a server; sqlite :memory: has one.');
        }

        $this->openSecondConnection();
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    public function test_the_members_are_read_past_the_snapshot_so_that_one_just_registered_joins(): void
    {
        $administrator = Member::factory()->administrator()->create();
        $newcomer = null;
        Group::creating(function () use (&$newcomer): void {
            // The transaction's snapshot is fixed by now; a plain read would miss this member.
            $newcomer = $this->onSecondConnection(fn () => Member::factory()->create());
        });

        $group = app(CreateDefaultGroup::class)($administrator, 'Harbor square');

        $this->assertNotNull($group);
        $this->assertTrue($group->members()->where('member_id', $newcomer->getKey())->exists());
    }
}
