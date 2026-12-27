<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Features\Notifications\Serializers\McpNotificationSerializer;
use App\Features\Notifications\Serializers\NotificationFeedSerializer;
use App\Models\AdminOperation;
use App\Models\Member;
use App\Models\MemberProfile;
use App\Models\Profile;
use App\Notifications\Member\ProfileEditedByAdministratorNotification;
use App\Notifications\Push\WebPushNudge;
use App\Support\SnsSettingKey;
use App\Support\Stream\StreamPage;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Concerns\FakesWebPushTransport;
use Tests\TestCase;

class MemberFieldsTest extends TestCase
{
    use FakesWebPushTransport;
    use RefreshDatabase;

    private Member $administrator;

    private Member $member;

    private Profile $item;

    /** On no form of the member's. */
    private Profile $hidden;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->administrator = $this->createAdmin();
        $this->actingAsAdmin($this->administrator);
        $this->setSnsSetting(SnsSettingKey::AdministratorsEditMembers, true);
        $this->member = Member::factory()->create(['name' => 'Hanako']);
        $this->item = Profile::factory()->create(['form_type' => 'input', 'is_edit_public_flag' => true, 'default_visibility' => Visibility::Members]);
        $this->hidden = Profile::factory()->create(['form_type' => 'input', 'is_disp_config' => false, 'is_disp_regist' => false]);
        MemberProfile::factory()->create(['member_id' => $this->member->id, 'profile_id' => $this->item->id, 'value' => 'before', 'visibility' => Visibility::Private]);
    }

    private function valueOf(Member $member, Profile $profile): ?string
    {
        return $member->memberProfiles()->where('profile_id', $profile->id)->value('value');
    }

    /** @param  array<string, mixed>  $sent */
    private function edit(array $sent, ?Member $member = null, string $query = ''): TestResponse
    {
        return $this->post('/admin/members/'.($member ?? $this->member)->id.'/fields'.$query, $sent);
    }

    public function test_while_the_setting_is_off_nothing_is_offered_and_a_page_left_open_changes_nothing(): void
    {
        $this->setSnsSetting(SnsSettingKey::AdministratorsEditMembers, false);

        $this->get('/admin/members')->assertInertia(fn (Assert $page) => $page->where('sameValueFields', [])->where('list.rows.0.editUrl', null)->etc());
        $this->get("/admin/members/{$this->member->id}/edit")->assertRedirect('/admin/members')->assertSessionHas('error');
        $this->edit(['name' => 'Taro', 'field_'.$this->item->id => 'after'])->assertSessionHas('error');
        $this->post('/admin/members/fields', ['ids' => [$this->member->id], 'field_'.$this->item->id => 'after'])->assertSessionHas('error');

        $this->assertSame(['Hanako', 'before'], [$this->member->refresh()->name, $this->valueOf($this->member, $this->item)]);
    }

    public function test_the_form_holds_the_nickname_and_every_item_with_its_audience(): void
    {
        $this->get("/admin/members/{$this->member->id}/edit")->assertInertia(fn (Assert $page) => $page
            ->component('member-fields', false)
            ->has('fields', 2)
            ->where('values.name', 'Hanako')
            ->where('values.field_'.$this->item->id, 'before')
            ->where('audiences.'.$this->item->id, __(Visibility::Private->label())));
    }

    public function test_an_edit_keeps_the_audience_tells_the_member_and_is_recorded_without_what_was_entered(): void
    {
        Mail::fake();

        $this->edit(['name' => 'Taro', 'field_'.$this->item->id => 'after', 'field_'.$this->hidden->id => 'S-12'])->assertSessionHasNoErrors();

        $row = $this->member->memberProfiles()->where('profile_id', $this->item->id)->sole();
        $this->assertSame(['Taro', 'after', Visibility::Private, 'S-12'], [$this->member->refresh()->name, $row->value, $row->visibility, $this->valueOf($this->member, $this->hidden)]);
        $told = $this->member->notifications()->sole()->data;
        $this->assertTrue($told['nickname']);
        $this->assertSame([$this->item->getCaption('en'), $this->hidden->getCaption('en')], array_column($told['fields'], 'en'));
        Mail::assertNothingOutgoing();

        $record = AdminOperation::query()->sole();
        $this->assertSame([$this->administrator->id, $this->member->id], [$record->actor_id, $record->member_id]);
        $this->assertDoesNotMatchRegularExpression('/Taro|Hanako|after|before|S-12/', (string) json_encode([$record->details, $told]));
    }

    public function test_the_member_reads_which_items_were_changed_and_is_led_to_their_own_form(): void
    {
        $this->edit(['name' => 'Taro', 'field_'.$this->item->id => 'after']);

        $row = $this->member->notifications()->sole();
        $push = (new WebPushNudge($row->data, $this->member->id))->toWebPush($this->member)->toArray();
        foreach ([__('%nickname%'), $this->item->getCaption(Profile::translationLang())] as $name) {
            $this->assertStringContainsString($name, $push['title']);
        }
        $this->actingAs($this->member, 'member')->get('/notifications')->assertOk()->assertSee($push['title'], false);
        $this->actingAs($this->member, 'member')->get('/member/edit/profile')->assertOk();
    }

    public function test_neither_the_email_address_nor_the_password_can_be_sent_along(): void
    {
        $before = $this->member->only(['email', 'password']);

        $this->edit(['name' => 'Taro', 'email' => 'x@example.com', 'password' => 'another-password', 'is_admin' => true]);

        $this->assertSame($before, $this->member->refresh()->only(['email', 'password']));
        $this->assertFalse($this->member->canAccessAdmin());
    }

    public function test_only_what_was_sent_in_the_form_is_saved(): void
    {
        $this->edit(['field_'.$this->item->id => 'after'], query: '?name=Taro')->assertSessionHasNoErrors();
        $this->assertSame('Hanako', $this->member->refresh()->name);

        $this->edit(['name' => 'Taro']);
        $this->assertSame('after', $this->valueOf($this->member, $this->item));
    }

    public function test_an_empty_nickname_and_a_value_already_taken_are_refused(): void
    {
        $unique = Profile::factory()->create(['form_type' => 'input', 'is_unique' => true]);
        MemberProfile::factory()->create(['member_id' => Member::factory()->create()->id, 'profile_id' => $unique->id, 'value' => 'A-1']);

        $this->edit(['name' => ' '])->assertSessionHasErrors('name');
        $this->edit(['name' => 'Taro', 'field_'.$unique->id => 'A-1'])->assertSessionHasErrors('field_'.$unique->id);

        $this->assertSame('Hanako', $this->member->refresh()->name);
    }

    public function test_a_save_that_changes_nothing_tells_nobody(): void
    {
        $this->edit(['name' => 'Hanako', 'field_'.$this->item->id => 'before']);

        $this->assertSame(0, $this->member->notifications()->count());
        $this->assertSame(0, AdminOperation::query()->count());
    }

    public function test_an_edit_that_cannot_be_told_does_not_stand(): void
    {
        $this->member->notifications()->getRelated()::creating(static fn () => throw new RuntimeException('full'));

        $this->edit(['name' => 'Taro'])->assertServerError();

        $this->assertSame('Hanako', $this->member->refresh()->name);
        $this->assertSame(0, AdminOperation::query()->count());
    }

    public function test_the_owner_of_an_ai_account_is_told_in_its_place(): void
    {
        $ai = Member::factory()->aiAccount($this->member)->create(['name' => 'Robo']);

        $this->edit(['name' => 'Bolt'], $ai);

        $this->assertSame(0, $ai->notifications()->count());
        $row = $this->member->notifications()->sole();
        $this->assertSame([ProfileEditedByAdministratorNotification::KIND, $ai->id], [$row->data['kind'], $row->data['ai_account_id']]);
        $this->assertStringContainsString('Bolt', (new WebPushNudge($row->data, NotificationFeedSerializer::actorId($row)))->toWebPush($this->member)->toArray()['title']);
    }

    public function test_an_administrator_is_not_told_of_their_own_edit_of_themselves(): void
    {
        $this->edit(['name' => 'Boss'], $this->administrator);

        $this->assertSame('Boss', $this->administrator->refresh()->name);
        $this->assertSame(0, $this->administrator->notifications()->count());
        $this->assertSame(1, AdminOperation::query()->count());
    }

    public function test_one_value_is_given_to_the_members_chosen_and_to_nobody_else(): void
    {
        [$other, $left] = Member::factory()->count(2)->create()->all();

        $this->post('/admin/members/fields', ['ids' => [$this->member->id, $other->id], 'field_'.$this->item->id => 'Sales'])->assertSessionHasNoErrors();

        $this->assertSame(['Sales', 'Sales', null], array_map(fn (Member $member): ?string => $this->valueOf($member, $this->item), [$this->member, $other, $left]));
        $this->assertSame([1, 1, 0], array_map(static fn (Member $member): int => $member->notifications()->count(), [$this->member, $other, $left]));
        $record = AdminOperation::query()->sole();
        $this->assertSame([$this->member->id, $other->id], $record->details['member_ids']);
        $this->get('/admin/operations')->assertOk()->assertSee("ID: {$this->member->id}, {$other->id}", false);
    }

    public function test_several_members_cannot_be_given_one_nickname_or_one_unique_value(): void
    {
        $unique = Profile::factory()->create(['form_type' => 'input', 'is_unique' => true]);

        foreach (['name' => 'Same', 'field_'.$unique->id => 'A-1'] as $key => $value) {
            $this->post('/admin/members/fields', ['ids' => [$this->member->id], $key => $value])->assertSessionHas('error');
        }

        $this->assertSame(['Hanako', null], [$this->member->refresh()->name, $this->valueOf($this->member, $unique)]);
    }

    public function test_a_member_who_is_no_administrator_is_refused(): void
    {
        $this->actingAs(Member::factory()->create(), 'member');

        $this->get("/admin/members/{$this->member->id}/edit")->assertForbidden();
        $this->edit(['name' => 'Taro'])->assertForbidden();
        $this->post('/admin/members/fields', ['ids' => [$this->member->id], 'field_'.$this->item->id => 'x'])->assertForbidden();
    }

    public function test_the_members_form_says_so_only_while_the_setting_is_on(): void
    {
        $note = 'You are told in your notifications when they do.';
        $this->actingAs($this->member, 'member');

        foreach ([true, false] as $on) {
            $this->setSnsSetting(SnsSettingKey::AdministratorsEditMembers, $on);
            $this->setSnsSetting(SnsSettingKey::SurfaceMode, 'modern_only');
            $this->get('/member/edit/profile')->assertInertia(fn (Assert $page) => $page->where('administratorsEdit', $on)->etc());
            $this->setSnsSetting(SnsSettingKey::SurfaceMode, 'classic_only');
            $response = $this->get('/member/edit/profile')->assertOk();
            $on ? $response->assertSee($note) : $response->assertDontSee($note);
        }
    }

    public function test_an_audience_chosen_before_the_site_fixed_it_is_still_there_when_the_choice_comes_back(): void
    {
        $this->item->update(['is_edit_public_flag' => false]);

        $this->edit(['field_'.$this->item->id => 'after'])->assertSessionHasNoErrors();
        $this->assertSame(Visibility::Private, $this->member->memberProfiles()->sole()->visibility);

        $this->actingAs($this->member, 'member')->post('/member/edit/profile', ['name' => 'Hanako', 'profile' => [$this->item->id => 'mine']])->assertSessionHasNoErrors();
        $this->assertSame(['mine', Visibility::Private], [$this->valueOf($this->member, $this->item), $this->member->memberProfiles()->sole()->visibility]);
    }

    public function test_an_item_left_empty_is_emptied_also_of_what_the_form_cannot_show(): void
    {
        $birthday = Profile::factory()->preset('birthday')->create(['form_type' => 'date', 'is_edit_public_flag' => true]);
        MemberProfile::factory()->create(['member_id' => $this->member->id, 'profile_id' => $birthday->id, 'value' => '0-5-3', 'value_datetime' => null, 'visibility' => Visibility::Private]);

        $this->post('/admin/members/fields', ['ids' => [$this->member->id], 'field_'.$birthday->id => ''])->assertSessionHasNoErrors();

        $row = $this->member->memberProfiles()->where('profile_id', $birthday->id)->sole();
        $this->assertSame([null, null, Visibility::Private], [$row->value, $row->value_datetime, $row->visibility]);
        $this->assertSame(1, $this->member->notifications()->count());
    }

    public function test_a_push_that_cannot_be_queued_harms_neither_the_edit_nor_its_record(): void
    {
        $this->configureVapid();
        $other = Member::factory()->create();
        $this->member->updatePushSubscription('https://push.example/a', str_repeat('p', 87), str_repeat('a', 22), 'aes128gcm');
        config(['queue.default' => 'database']);
        $refused = 0;
        Event::listen(function (JobQueueing $event) use (&$refused): void {
            $refused++;
            throw new RuntimeException('the queue is down');
        });

        $this->post('/admin/members/fields', ['ids' => [$this->member->id, $other->id], 'field_'.$this->item->id => 'Sales'])->assertRedirect()->assertSessionHas('status');

        $this->assertSame(1, $refused);
        $this->assertSame([$this->member->id, $other->id], AdminOperation::query()->sole()->details['member_ids']);
    }

    public function test_an_assistant_is_not_told_that_the_member_did_it(): void
    {
        $this->edit(['name' => 'Taro']);

        $row = McpNotificationSerializer::page(new StreamPage($this->member->notifications()->get(), false), 1, $this->member->refresh())['notifications'][0];

        $this->assertSame(['own-profile', null, null], [$row['about'], $row['memberId'], $row['memberName']]);
    }
}
