<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Features\AdminOperations\AdminOperationType;
use App\Features\Auth\Actions\CreateInviteLink;
use App\Filament\Pages\InviteMembers;
use App\Filament\Widgets\InviteLinksWidget;
use App\Models\Member;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\CapturesSecurityLog;
use Tests\TestCase;

class InviteLinksWidgetTest extends TestCase
{
    use CapturesSecurityLog;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin($this->createAdmin());
        $this->captureSecurityLog();
    }

    public function test_the_invite_page_lists_invite_links_only_while_there_are_some(): void
    {
        $this->get(InviteMembers::getUrl())->assertOk()->assertDontSeeLivewire(InviteLinksWidget::class);

        app(CreateInviteLink::class)(Member::factory()->create(), 7, null);

        $this->get(InviteMembers::getUrl())->assertOk()->assertSeeLivewire(InviteLinksWidget::class);
        $this->get(Filament::getPanel('admin')->getUrl())->assertDontSeeLivewire(InviteLinksWidget::class);
    }

    public function test_an_administrator_stops_a_members_link_and_the_operation_is_recorded(): void
    {
        $maker = Member::factory()->create();
        $link = app(CreateInviteLink::class)($maker, 7, 10);

        Livewire::test(InviteLinksWidget::class)
            ->assertCanSeeTableRecords([$link])
            ->assertSee($maker->name)
            ->callAction(TestAction::make('stop')->table($link))
            ->assertNotified(__('The invite link was stopped.'));

        $this->assertModelMissing($link);
        $this->assertDatabaseHas('admin_operations', ['operation' => AdminOperationType::InviteLinkStopped->value, 'member_id' => $maker->id]);
    }
}
