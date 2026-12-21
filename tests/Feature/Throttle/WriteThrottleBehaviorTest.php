<?php

namespace Tests\Feature\Throttle;

use App\Models\Diary;
use App\Models\Member;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The limit is lowered through config() rather than by firing the default 30 requests. An empty body
 * is enough: ThrottleRequests counts the hit before the controller runs, so a 302/422/404 from
 * validation still counts.
 */
class WriteThrottleBehaviorTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string, string, string}> */
    public static function limiters(): array
    {
        // limiter => [per-member config key, per-IP config key, cheapest representative route]
        return [
            'posting' => ['posting', 'posting_ip', '/diary/create'],
            'direct-message-send' => ['direct_message', 'direct_message_ip', '/message/sendToFriend'],
            'friend-request' => ['friend', 'friend_ip', '/friend/link'],
            'group-join' => ['group', 'group_ip', '/groups/1/join'],
            'reaction' => ['reaction', 'reaction_ip', '/groups/1/talk/messages/1/reactions'],
        ];
    }

    #[DataProvider('limiters')]
    public function test_per_member_limb_throttles_and_isolates_by_member(string $memberKey, string $ipKey, string $uri): void
    {
        // Per-member limb tight (2); per-IP limb loose enough that it never trips first.
        config(["openpne.throttle.{$memberKey}" => 2, "openpne.throttle.{$ipKey}" => 1000]);

        $a = Member::factory()->create();
        $this->assertNotSame(429, $this->postAs($a, $uri)->status());
        $this->assertNotSame(429, $this->postAs($a, $uri)->status());
        $this->postAs($a, $uri)->assertStatus(429);

        // A second member has an independent per-member bucket, so their first write is not throttled.
        $b = Member::factory()->create();
        $this->assertNotSame(429, $this->postAs($b, $uri)->status());
    }

    public function test_the_reactor_list_read_has_its_own_per_member_budget(): void
    {
        config(['openpne.throttle.reaction_read' => 2, 'openpne.throttle.reaction_read_ip' => 1000, 'openpne.throttle.reaction' => 1000]);

        $a = Member::factory()->create();
        $uri = '/groups/1/talk/messages/1/reactions';
        $this->assertNotSame(429, $this->getAs($a, $uri)->status());
        $this->assertNotSame(429, $this->getAs($a, $uri)->status());
        $this->getAs($a, $uri)->assertStatus(429);

        // The read and the write are budgeted apart: a member out of reads can still react.
        $this->assertNotSame(429, $this->postAs($a, $uri)->status());

        $b = Member::factory()->create();
        $this->assertNotSame(429, $this->getAs($b, $uri)->status());
    }

    public function test_a_guest_search_counts_by_address(): void
    {
        config(['openpne.throttle.search' => 2, 'openpne.throttle.search_ip' => 1000]);

        $this->get('/diary/search?keyword=a')->assertOk();
        $this->get('/diary/search?keyword=a')->assertOk();
        $this->get('/diary/search?keyword=a')->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->get('/diary/search?keyword=a')->assertOk();
    }

    public function test_a_member_search_counts_by_member(): void
    {
        config(['openpne.throttle.search' => 2, 'openpne.throttle.search_ip' => 1000]);

        $a = Member::factory()->create();
        $this->assertNotSame(429, $this->getAs($a, '/member/search?name=a')->status());
        $this->assertNotSame(429, $this->getAs($a, '/groups?keyword=a')->status());
        $this->getAs($a, '/member/search?name=a')->assertStatus(429);

        $b = Member::factory()->create();
        $this->assertNotSame(429, $this->getAs($b, '/member/search?name=a')->status());
    }

    public function test_a_member_archive_spends_the_search_budget_only_under_a_keyword(): void
    {
        config(['openpne.throttle.search' => 2, 'openpne.throttle.search_ip' => 1000]);

        $a = Member::factory()->create();
        $archive = "/diary/listMember/{$a->getKey()}";
        foreach ([$archive, "{$archive}?keyword=", "{$archive}?keyword=%20%09", "{$archive}?keyword=%E3%80%80", "{$archive}?keyword[]=a", "{$archive}/2026/12"] as $uri) {
            foreach (range(1, 3) as $ignored) {
                $this->assertSame(200, $this->getAs($a, $uri)->status(), $uri);
            }
        }

        $this->assertNotSame(429, $this->getAs($a, '/diary/search?keyword=a')->status());
        $this->assertNotSame(429, $this->getAs($a, "{$archive}?keyword=a")->status());
        $this->getAs($a, "{$archive}/2026/12?keyword=a")->assertStatus(429);
    }

    public function test_a_member_archive_counts_a_keyword_the_search_would_reject(): void
    {
        config(['openpne.throttle.search' => 1, 'openpne.throttle.search_ip' => 1000]);

        $a = Member::factory()->create();
        $archive = "/diary/listMember/{$a->getKey()}";
        $this->assertNotSame(429, $this->getAs($a, "{$archive}?keyword=".str_repeat('a', 500))->status());
        $this->getAs($a, "{$archive}?keyword=a")->assertStatus(429);
    }

    public function test_a_guest_reading_a_web_public_archive_counts_by_address_under_a_keyword(): void
    {
        config(['openpne.throttle.search' => 1, 'openpne.throttle.search_ip' => 1000]);

        $author = Member::factory()->create();
        Diary::factory()->create(['member_id' => $author->getKey(), 'visibility' => Visibility::Open]);
        $archive = "/diary/listMember/{$author->getKey()}?keyword=a";
        $this->get($archive)->assertOk();
        $this->get($archive)->assertStatus(429);
    }

    public function test_a_keyword_free_site_search_still_counts(): void
    {
        config(['openpne.throttle.search' => 2, 'openpne.throttle.search_ip' => 1000]);

        $a = Member::factory()->create();
        $this->assertNotSame(429, $this->getAs($a, '/diary/search')->status());
        $this->assertNotSame(429, $this->getAs($a, '/member/search')->status());
        $this->getAs($a, '/diary/search')->assertStatus(429);
    }

    public function test_per_ip_limb_caps_across_members_sharing_an_address(): void
    {
        // Member limb off, IP limb tight: two members on one address (127.0.0.1 in tests) share it.
        config(['openpne.throttle.posting' => 0, 'openpne.throttle.posting_ip' => 2]);

        $a = Member::factory()->create();
        $this->assertNotSame(429, $this->postAs($a, '/diary/create')->status());
        $this->assertNotSame(429, $this->postAs($a, '/diary/create')->status());

        $b = Member::factory()->create();
        $this->postAs($b, '/diary/create')->assertStatus(429);
    }

    public function test_disabling_both_limbs_lets_every_write_through(): void
    {
        // Both limbs 0 -> the limiter returns Limit::none() alone, the only shape ThrottleRequests
        // treats as unlimited (an in-array none() would degrade to a shared-key limit).
        config(['openpne.throttle.posting' => 0, 'openpne.throttle.posting_ip' => 0]);

        $member = Member::factory()->create();
        foreach (range(1, 5) as $ignored) {
            $this->assertNotSame(429, $this->postAs($member, '/diary/create')->status());
        }
    }

    /**
     * A clean session, so AuthenticateSession never faults on a password hash left by a previous
     * member and replaces the asserted status with its 302 (the hit still counts, ThrottleRequests
     * running first). Rate-limiter state lives in the cache store, so flushing the session does not
     * reset the counters.
     */
    private function postAs(Member $member, string $uri): TestResponse
    {
        $this->flushSession();

        return $this->actingAs($member)->post($uri);
    }

    private function getAs(Member $member, string $uri): TestResponse
    {
        $this->flushSession();

        return $this->actingAs($member)->getJson($uri);
    }
}
