<?php

declare(strict_types=1);

namespace Tests\Feature\AiAccount;

use App\Models\Member;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AiAccountFriendRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_classic_offers_a_request_on_a_members_profile_and_not_on_an_ai_accounts(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $viewer = Member::factory()->create();
        $member = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount()->create();
        $link = fn (Member $target): string => 'href="'.route('friend.link.show', ['id' => $target->getKey()]).'"';

        $this->logInMember($viewer)->get(route('member.profile.show', $member))->assertOk()->assertSee($link($member), false);
        $this->logInMember($viewer)->get(route('member.profile.show', $aiAccount))->assertOk()
            ->assertDontSee($link($aiAccount), false)
            ->assertDontSee('id="informationAboutThisIsYourProfilePage"', false);
    }

    public function test_modern_offers_no_request_but_keeps_the_way_to_one_already_sent(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $viewer = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount()->create();
        $status = fn (?string $expected) => $this->logInMember($viewer)->get(route('member.profile.show', $aiAccount))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('profile.friendStatus', $expected));

        $status(null);

        $this->requestFrom($viewer, $aiAccount);
        $status('sent');
    }

    #[DataProvider('surfaces')]
    public function test_the_request_form_sends_the_member_back_to_the_ai_accounts_profile(string $mode): void
    {
        config(['openpne.surface_mode' => $mode]);
        $aiAccount = Member::factory()->aiAccount()->create();

        $this->logInMember(Member::factory()->create())->get(route('friend.link.show', ['id' => $aiAccount->getKey()]))
            ->assertRedirect(route('member.profile.show', $aiAccount))
            ->assertSessionHas('error', 'An AI account cannot answer a friend request.');
    }

    #[DataProvider('surfaces')]
    public function test_a_form_opened_before_is_refused_and_a_request_already_sent_can_be_taken_back(string $mode): void
    {
        config(['openpne.surface_mode' => $mode]);
        $viewer = Member::factory()->create();
        $aiAccount = Member::factory()->aiAccount()->create();

        $this->logInMember($viewer)->post(route('friend.link'), ['target_id' => $aiAccount->getKey()])
            ->assertRedirect($mode === 'modern_default' ? route('friend.list') : route('member.profile.show', $aiAccount))
            ->assertSessionHas('error', 'An AI account cannot answer a friend request.');
        $this->assertDatabaseCount('friend_requests', 0);

        $this->requestFrom($viewer, $aiAccount);
        $this->logInMember($viewer)->post(route('friend.cancel'), ['target_id' => $aiAccount->getKey()])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('friend_requests', 0);
    }

    /** @return array<string, array{string}> */
    public static function surfaces(): array
    {
        return ['Classic' => ['classic_default'], 'Modern' => ['modern_default']];
    }

    /** A request sent before they were refused, which no action writes any more. */
    private function requestFrom(Member $requester, Member $target): void
    {
        DB::table('friend_requests')->insert([
            'requester_id' => $requester->getKey(),
            'target_id' => $target->getKey(),
            'created_at' => now(),
        ]);
    }
}
