<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Admin\Operations\OperationHistoryScreen;
use App\Features\AdminOperations\AdminOperationCategory;
use App\Features\AdminOperations\AdminOperationType;
use App\Models\AdminOperation;
use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OperationHistoryScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite()->actingAsAdmin();
    }

    public function test_the_list_shows_and_filters(): void
    {
        $admin = auth('member')->id();
        $member = Member::factory()->create(['name' => '<b>Hanako</b>']);
        $record = fn (AdminOperationType $type, ?int $actor): AdminOperation => AdminOperation::create(['operation' => $type, 'actor_id' => $actor, 'member_id' => $member->id]);
        $ban = $record(AdminOperationType::MemberBanned, $admin);
        $email = $record(AdminOperationType::MemberEmailChanged, null);
        $gone = $record(AdminOperationType::MemberUnbanned, 99999);
        $settings = AdminOperation::create(['operation' => AdminOperationType::SettingsChanged, 'actor_id' => $admin, 'details' => ['screen' => 'NoLongerThere', 'items' => ['no_longer_there']]]);

        $rows = array_column($this->rows(), null, 'id');
        $this->assertSame([$settings->id, $gone->id, $email->id, $ban->id], array_keys($rows));
        $this->assertSame('Rejected the login of <b>Hanako</b> (ID: '.$member->id.')', $rows[$ban->id]['operation']);
        $this->assertSame($admin, $rows[$ban->id]['actorId']);
        $this->assertSame('Command on the server', $rows[$email->id]['actor']);
        $this->assertSame(['Withdrawn member (ID: 99999)', null], [$rows[$gone->id]['actor'], $rows[$gone->id]['actorId']]);
        $this->assertSame(['Changed settings', null], [$rows[$settings->id]['operation'], $rows[$settings->id]['note']]);

        foreach ([
            [['actor' => 'command'], [$email]],
            [['actor' => (string) $admin], [$settings, $ban]],
            [['category' => AdminOperationCategory::Settings->value], [$settings]],
            [['actor' => '12345', 'category' => 'x'], [$settings, $gone, $email, $ban]],
        ] as [$query, $found]) {
            $this->assertSame(array_map(fn (AdminOperation $operation): int => $operation->id, $found), array_column($this->rows($query), 'id'));
        }
    }

    /** As after going back to this version from a later one. */
    public function test_an_operation_this_version_does_not_know_does_not_break_the_list(): void
    {
        $known = AdminOperation::create(['operation' => AdminOperationType::MembersExported]);
        DB::table('admin_operations')->insert([
            ['operation' => 'later.kind', 'subject' => null, 'created_at' => now()],
            ['operation' => 'item.created', 'subject' => 'later_subject', 'created_at' => now()],
        ]);

        $this->assertSame([$known->id], array_column($this->rows(), 'id'));
    }

    public function test_nothing_changes_it_and_a_member_does_not_see_it(): void
    {
        foreach (['POST', 'PUT', 'DELETE'] as $method) {
            $this->call($method, OperationHistoryScreen::getUrl())->assertMethodNotAllowed();
        }
        $this->signOutAdmin();
        $this->actingAs(Member::factory()->create(), 'member')->get(OperationHistoryScreen::getUrl())->assertForbidden();
    }

    /**
     * @param  array<string, string>  $query
     * @return list<array<string, mixed>>
     */
    private function rows(array $query = []): array
    {
        return $this->get(OperationHistoryScreen::getUrl().'?'.http_build_query($query))->assertOk()->inertiaProps('list.rows');
    }
}
