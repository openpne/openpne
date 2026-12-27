<?php

declare(strict_types=1);

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTalk\Call\TalkCall;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\TalkCallPerson;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/** docs/internals/talk-calls.md */
class TalkCallTest extends TalkTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.calls.enabled' => true]);
    }

    private function join(Group $group, Member $member): TestResponse
    {
        return $this->actingAs($member, 'member')->postJson("/groups/{$group->getKey()}/talk/call");
    }

    /** @param  list<array{to: int, body: string}>  $signals */
    private function exchange(Group $group, Member $member, int $person, array $signals = [], int $read = 0): TestResponse
    {
        return $this->actingAs($member, 'member')->postJson("/groups/{$group->getKey()}/talk/call/{$person}", ['read' => $read, 'signals' => $signals]);
    }

    public function test_what_one_says_reaches_the_other_once_and_nobody_else(): void
    {
        $group = $this->group();
        [$a, $b, $c] = [$this->memberOf($group), $this->memberOf($group), $this->memberOf($group)];
        [$pa, $pb, $pc] = array_map(fn (Member $m): int => $this->join($group, $m)->assertOk()->json('person'), [$a, $b, $c]);

        $this->exchange($group, $b, $pb, [['to' => $pa, 'body' => 'offer']])->assertOk()->assertJsonPath('signals', []);
        $heard = $this->exchange($group, $a, $pa)->assertJsonPath('signals.0.from', $pb)->assertJsonPath('signals.0.body', 'offer')->json('signals.0.id');
        $this->exchange($group, $c, $pc)->assertJsonPath('signals', []);
        // Kept until it is said to be read, as the answer may have been lost.
        $this->exchange($group, $a, $pa)->assertJsonCount(1, 'signals');
        $this->exchange($group, $a, $pa, read: $heard)->assertJsonPath('signals', []);
        $this->assertSame(0, DB::table('talk_call_signals')->count());
    }

    public function test_nobody_speaks_as_another_or_into_another_groups_call(): void
    {
        [$group, $other] = [$this->group(), $this->group()];
        [$a, $b, $stranger] = [$this->memberOf($group), $this->memberOf($group), $this->memberOf($other)];
        $pa = $this->join($group, $a)->json('person');
        $ps = $this->join($other, $stranger)->json('person');

        $this->exchange($group, $b, $pa)->assertStatus(410);
        $this->exchange($group, $stranger, $pa)->assertNotFound();
        $this->exchange($other, $stranger, $ps, [['to' => $pa, 'body' => 'offer']])->assertOk();
        $this->exchange($group, $a, $pa)->assertJsonPath('signals', []);
        $this->actingAs($b, 'member')->postJson("/groups/{$group->getKey()}/talk/call/{$pa}/leave")->assertNoContent();
        $this->assertModelExists(TalkCallPerson::query()->findOrFail($pa));
    }

    public function test_only_a_member_of_the_group_and_only_where_calls_are_on(): void
    {
        $group = $this->group();
        $this->join($group, Member::factory()->create())->assertNotFound();

        $member = $this->memberOf($group);
        config(['openpne.calls.enabled' => false]);
        $this->join($group, $member)->assertNotFound();
        $this->get("/groups/{$group->getKey()}/talk")->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        config(['openpne.calls.enabled' => true]);
        $this->get("/groups/{$group->getKey()}/talk")->assertHeader('Permissions-Policy', 'camera=(), microphone=(self), geolocation=()');
    }

    public function test_a_fifth_is_refused_until_one_is_gone_without_a_word(): void
    {
        $group = $this->group();
        $first = $this->memberOf($group);
        $this->join($group, $first)->assertOk();
        foreach (range(2, TalkCall::MOST_PEOPLE) as $_) {
            $this->join($group, $this->memberOf($group))->assertOk();
        }
        $fifth = $this->memberOf($group);
        $this->join($group, $fifth)->assertStatus(409)->assertJsonPath('reason', 'full');

        TalkCallPerson::query()->where('member_id', $first->getKey())->update(['seen_at' => now()->subSeconds(TalkCall::GONE_SECONDS + 1)]);
        $this->join($group, $fifth)->assertOk()->assertJsonCount(TalkCall::MOST_PEOPLE, 'people');
    }

    public function test_a_second_device_takes_the_place_of_the_first(): void
    {
        $group = $this->group();
        $member = $this->memberOf($group);
        $first = $this->join($group, $member)->json('person');
        $second = $this->join($group, $member)->assertJsonCount(1, 'people')->json('person');

        $this->exchange($group, $member, $first)->assertStatus(410);
        $this->exchange($group, $member, $second)->assertOk();
    }

    public function test_who_is_removed_from_the_group_is_off_the_list_of_the_others(): void
    {
        $group = $this->group();
        [$stays, $goes] = [$this->memberOf($group), $this->memberOf($group)];
        $person = $this->join($group, $stays)->json('person');
        $gone = $this->join($group, $goes)->json('person');
        DB::table('group_members')->where('member_id', $goes->getKey())->delete();
        $this->app->forgetScopedInstances();

        $this->exchange($group, $stays, $person)->assertJsonCount(1, 'people');
        $this->exchange($group, $goes, $gone)->assertNotFound();
    }

    public function test_the_talk_says_once_that_a_call_began_and_shows_who_is_there(): void
    {
        $group = $this->group();
        [$a, $b] = [$this->memberOf($group), $this->memberOf($group)];
        $this->actingAs($b, 'member')->getJson("/groups/{$group->getKey()}/talk/messages")->assertJsonPath('call', []);

        $person = $this->join($group, $a)->json('person');
        $this->join($group, $b);
        $this->assertSame([$a->getKey()], GroupMessage::query()->pluck('member_id')->all());
        $this->getJson("/groups/{$group->getKey()}/talk/messages")->assertJsonPath('call.0.member.id', $a->getKey())->assertJsonCount(2, 'call');

        $this->actingAs($a, 'member')->postJson("/groups/{$group->getKey()}/talk/call/{$person}/leave")->assertNoContent();
        $this->join($group, $a);
        $this->assertSame(1, GroupMessage::query()->count());
    }

    public function test_the_relays_password_is_the_one_coturn_works_out(): void
    {
        config(['openpne.calls.stun' => 'stun:a.example:3478', 'openpne.calls.turn' => 'turn:b.example:3478, turns:b.example:443?transport=tcp', 'openpne.calls.turn_secret' => 'north']);
        $group = $this->group();
        $servers = $this->join($group, $this->memberOf($group))->json('servers');

        $this->assertSame(['urls' => ['stun:a.example:3478']], $servers[0]);
        $this->assertSame(['turn:b.example:3478', 'turns:b.example:443?transport=tcp'], $servers[1]['urls']);
        $this->assertSame(base64_encode(hash_hmac('sha1', $servers[1]['username'], 'north', true)), $servers[1]['credential']);
        $this->assertGreaterThan(time(), (int) $servers[1]['username']);
    }
}
