<?php

declare(strict_types=1);

namespace Tests\Feature\SentOnce;

use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\SentOnce;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MigratesOncePerWorker;
use Tests\Concerns\OpensSecondConnection;
use Tests\TestCase;

/** The same form sent by two requests at once: the second has looked for the first before that wrote anything. */
class FormSendRaceTest extends TestCase
{
    use MigratesOncePerWorker, OpensSecondConnection;

    protected function setUp(): void
    {
        parent::setUp();

        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Two connections need a server; sqlite :memory: has one.');
        }
        $this->openSecondConnection();
        $this->setSnsSetting(Feature::Timeline->settingKey(), true);
    }

    protected function tearDown(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->closeSecondConnection();
        }

        parent::tearDown();
    }

    public function test_both_are_answered_with_the_one_post(): void
    {
        $member = Member::factory()->create();
        $this->actingAs($member);
        $key = [SentOnce::HEADER => bin2hex(random_bytes(16))];
        $sent = ['body' => 'once', 'visibility' => 1];

        $inner = null;
        $looked = false;
        DB::listen(function (QueryExecuted $query) use (&$inner, &$looked, $key, $sent): void {
            if (! $looked && str_contains($query->sql, 'select * from `mcp_writes`')) {
                $looked = true;
                $inner = $this->onSecondConnection(fn () => $this->post('/timeline/create', $sent, $key))->assertRedirect()->headers->get('Location');
            }
        });

        $outer = $this->post('/timeline/create', $sent, $key)->assertSessionHasNoErrors()->headers->get('Location');

        $this->assertNotNull($inner);
        $this->assertSame($inner, $outer);
        $this->assertSame(1, TimelinePost::query()->where('member_id', $member->getKey())->count());
    }
}
