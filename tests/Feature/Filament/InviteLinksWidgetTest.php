<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Features\AdminOperations\AdminOperationType;
use App\Features\Auth\Actions\CreateInviteLink;
use App\Features\Auth\Actions\IssueRegistrationToken;
use App\Features\Auth\RegistrationTokenSource;
use App\Filament\Pages\InviteMembers;
use App\Filament\Widgets\InviteLinksWidget;
use App\Models\Member;
use App\Support\SnsSettingKey;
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

    public function test_links_that_answer_404_are_not_listed(): void
    {
        app(CreateInviteLink::class)(Member::factory()->create(), 7, null);
        $this->setSnsSetting(SnsSettingKey::RegistrationMode, 'admin_only');

        $this->get(InviteMembers::getUrl())->assertOk()->assertDontSeeLivewire(InviteLinksWidget::class);
    }

    public function test_the_page_gives_the_form_back_when_a_stop_frees_a_seat(): void
    {
        $this->setSnsSetting(SnsSettingKey::MemberCapacity, Member::count() + 2);
        $maker = Member::factory()->create();
        $link = app(CreateInviteLink::class)($maker, 7, null);
        app(IssueRegistrationToken::class)('pending@example.com', RegistrationTokenSource::InviteLink, $maker, link: $link);
        $page = Livewire::test(InviteMembers::class)->assertDontSee(__('Send invitations'))->assertSee('pending@example.com');

        Livewire::test(InviteLinksWidget::class)
            ->callAction(TestAction::make('stop')->table($link))
            ->assertDispatched(InviteLinksWidget::STOPPED);

        $page->dispatch(InviteLinksWidget::STOPPED)->assertSee(__('Send invitations'))->assertDontSee('pending@example.com');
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
