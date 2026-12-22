<?php

declare(strict_types=1);

namespace Tests\Feature\Member;

use App\Features\Member\Actions\SetAvatar;
use App\Models\Member;
use App\Models\MemberImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\MigratesUpgradeTargetsOnce;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

class AvatarLockTest extends TestCase
{
    use MigratesUpgradeTargetsOnce, OpensSecondConnection;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Two connections need a server; sqlite :memory: has one.');
        }

        $this->openSecondConnection();
        Storage::fake('image_cache');
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    /** Were the first to hold the gap its own insert goes into, the second would wait on it, and two such waits are a deadlock. */
    public function test_two_members_first_avatars_do_not_wait_on_each_other(): void
    {
        [$first, $second] = Member::factory()->count(2)->create();
        $ran = false;
        MemberImage::creating(function () use (&$ran, $second): void {
            if (! $ran) {
                $ran = true;
                $this->onSecondConnection(fn () => app(SetAvatar::class)(Member::findOrFail($second->getKey()), UploadedFile::fake()->image('b.png', 10, 10)));
            }
        });

        app(SetAvatar::class)($first, UploadedFile::fake()->image('a.png', 10, 10));

        $this->assertTrue($ran);
        $this->assertNotNull($first->fresh()->avatar);
        $this->assertNotNull($second->fresh()->avatar);
    }
}
