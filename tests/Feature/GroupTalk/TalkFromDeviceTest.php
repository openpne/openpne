<?php

namespace Tests\Feature\GroupTalk;

use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Support\Carbon;

/** What the site does for a device that keeps talk (docs/internals/offline.md). */
class TalkFromDeviceTest extends TalkTestCase
{
    public function test_a_message_kept_for_one_member_is_not_written_under_another(): void
    {
        $group = $this->group();
        $author = $this->memberOf($group);

        $this->actingAs($this->memberOf($group))
            ->postJson("/groups/{$group->getKey()}/talk", ['body' => 'mine', 'send_key' => bin2hex(random_bytes(16)), 'sender_id' => $author->getKey()])
            ->assertConflict();

        $this->assertSame(0, GroupMessage::query()->count());
    }

    public function test_only_one_that_waited_tells_when_it_was_written(): void
    {
        Carbon::setTestNow('2027-01-13 09:00:00');
        $group = $this->group();
        $this->actingAs($this->memberOf($group));

        $this->postJson("/groups/{$group->getKey()}/talk", ['body' => 'at once', 'written_seconds_ago' => 299])->assertCreated()->assertJsonPath('writtenAt', null);
        $this->postJson("/groups/{$group->getKey()}/talk", ['body' => 'waited', 'written_seconds_ago' => 7200])->assertCreated();

        $this->assertTrue(GroupMessage::query()->where('body', 'waited')->sole()->written_at->equalTo(now()->subHours(2)));
    }

    public function test_a_device_is_given_the_members_own_talks_and_nothing_is_marked_read(): void
    {
        $mine = $this->group();
        $other = $this->group();
        $member = $this->memberOf($mine);
        $author = $this->memberOf($mine);
        $create = app(CreateGroupMessage::class);
        $create($author, $mine, 'for us');
        $create($this->memberOf($other), $other, 'for others');

        $answer = $this->actingAs($member)->getJson('/offline/talk')
            ->assertOk()
            ->assertJsonPath('memberId', $member->getKey())
            ->assertJsonCount(1, 'rooms')
            ->assertJsonPath('rooms.0.page.messages.0.body', 'for us')
            ->assertDontSee('for others');

        $this->assertStringContainsString('no-store', $answer->headers->get('Cache-Control'));
        $this->assertNotNull($this->getJson('/offline/talk')->json('rooms.0.talkUnreadSnapshot'), 'still unread');
    }

    public function test_a_guest_is_refused_and_a_site_without_it_has_no_such_address(): void
    {
        $this->getJson('/offline/talk')->assertUnauthorized();

        $this->setSnsSetting(SnsSettingKey::FeatureOfflineEnabled, false);
        $this->actingAs(Member::factory()->create())->getJson('/offline/talk')->assertNotFound();
    }
}
