<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\Timeline\Actions\CreateTimelinePost;
use App\Features\Timeline\Data\TimelinePostFormData;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ListNotificationsTool;
use App\Mcp\Tools\MarkNotificationsReadTool;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Notifications\DirectMessage\DirectMessageReceivedNotification;
use App\Notifications\GroupTalk\GroupTalkMentionedNotification;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Support\Str;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Sanctum\Sanctum;

class NotificationToolsTest extends McpTestCase
{
    private Member $me;

    private Member $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(Feature::Timeline->settingKey(), true);
        $this->setSnsSetting(SnsSettingKey::TimelinePostingEnabled, true);
        [$this->me, $this->other] = [Member::factory()->create(), Member::factory()->create()];
        Sanctum::actingAs($this->me, McpAbilities::granted(readOnly: false));
    }

    private function told(string $body = 'Good morning'): TimelinePost
    {
        return app(CreateTimelinePost::class)($this->other, new TimelinePostFormData($body, Visibility::Members));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function listed(array $arguments = []): array
    {
        $answer = [];
        OpenPneServer::tool(ListNotificationsTool::class, $arguments)->assertOk()->assertStructuredContent(function (AssertableJson $json) use (&$answer): void {
            $answer = $json->toArray();
            $json->etc();
        });

        return $answer;
    }

    public function test_a_notification_says_what_happened_and_where_it_leads(): void
    {
        $post = $this->told();
        $answer = $this->listed();

        $this->assertSame([1, false, null], [$answer['unreadCount'], $answer['hasOlder'], $answer['olderCursor']]);
        $row = $answer['notifications'][0];
        $this->assertStringContainsString($this->other->name, $row['text']);
        $this->assertSame(['Good morning', false, 'timeline-post', $post->getKey(), $this->other->getKey(), false], [$row['excerpt'], $row['read'], $row['about'], $row['aboutId'], $row['memberId'], $row['memberIsAi']]);
        $this->assertSame(1, $this->me->unreadNotifications()->count(), 'Listing marks nothing.');
    }

    public function test_it_is_told_in_the_language_of_the_member(): void
    {
        $this->told();
        $this->me->forceFill(['locale' => 'en'])->save();

        $this->assertSame($this->other->name.' posted to the timeline.', $this->listed()['notifications'][0]['text']);
        $this->assertSame('ja', app()->getLocale());
    }

    public function test_a_mention_in_a_talk_names_its_group(): void
    {
        $group = $this->group();
        $message = $this->say($group, $this->other, 'Hi');
        $this->me->notifications()->create(['id' => (string) Str::uuid(), 'type' => GroupTalkMentionedNotification::class, 'data' => ['kind' => 'group_talk_mention', 'message_id' => $message->getKey(), 'group_id' => $group->getKey(), 'author_id' => $this->other->getKey()]]);

        $row = $this->listed()['notifications'][0];
        $this->assertSame(['talk-message', $message->getKey(), $group->getKey()], [$row['about'], $row['aboutId'], $row['groupId']]);
    }

    public function test_what_can_no_longer_be_read_is_not_quoted(): void
    {
        $this->told()->update(['visibility' => Visibility::Private]);

        $this->assertNull($this->listed()['notifications'][0]['excerpt']);
    }

    public function test_only_the_ones_named_are_marked_and_another_members_never(): void
    {
        $this->told();
        $this->told();
        $theirs = Member::factory()->create();
        $theirs->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'x', 'data' => ['kind' => 'x']]);
        [$first, $second] = $this->listed()['notifications'];

        OpenPneServer::tool(MarkNotificationsReadTool::class, ['all' => false, 'notification_ids' => [$first['notificationId'], $theirs->notifications()->sole()->getKey()]])
            ->assertOk()->assertStructuredContent(['unreadCount' => 1]);

        $this->assertSame(1, $theirs->unreadNotifications()->count());
        $this->assertSame([$second['notificationId']], array_column($this->listed(['unread_only' => true])['notifications'], 'notificationId'));
        $this->assertCount(2, $this->listed()['notifications']);
    }

    public function test_all_are_marked_only_when_asked_for_by_name(): void
    {
        $this->told();
        $this->told();

        foreach ([[], ['all' => false], ['all' => null, 'notification_ids' => null], ['notification_ids' => []], ['notification_ids' => ['x']], ['notification_ids' => [(string) Str::uuid()], 'all' => true]] as $arguments) {
            OpenPneServer::tool(MarkNotificationsReadTool::class, $arguments)->assertHasErrors();
        }
        $this->assertSame(2, $this->me->unreadNotifications()->count());

        OpenPneServer::tool(MarkNotificationsReadTool::class, ['all' => true])->assertOk()->assertStructuredContent(['unreadCount' => 0]);
    }

    public function test_those_of_a_unit_switched_off_are_neither_listed_nor_marked(): void
    {
        $this->told();
        $this->setSnsSetting(Feature::Timeline->settingKey(), false);

        $this->assertSame([[], 0], [$this->listed()['notifications'], $this->listed()['unreadCount']]);
        OpenPneServer::tool(MarkNotificationsReadTool::class, ['all' => true])->assertOk();
        $this->assertSame(1, $this->me->unreadNotifications()->count());
    }

    public function test_a_token_kept_from_the_messages_is_not_shown_their_notifications(): void
    {
        $this->told();
        $this->me->notifications()->create(['id' => (string) Str::uuid(), 'type' => DirectMessageReceivedNotification::class, 'data' => ['kind' => 'direct_message_received', 'sender_id' => $this->other->getKey()]]);
        $this->assertSame([2, 2], [$this->listed()['unreadCount'], count($this->listed()['notifications'])]);

        Sanctum::actingAs($this->me, McpAbilities::granted(readOnly: false, messages: false));

        $this->assertSame([1, 1], [$this->listed()['unreadCount'], count($this->listed()['notifications'])]);
        OpenPneServer::tool(MarkNotificationsReadTool::class, ['all' => true])->assertStructuredContent(['unreadCount' => 0]);
        $this->assertSame(1, $this->me->unreadNotifications()->count());
    }

    public function test_pages_follow_each_other(): void
    {
        for ($i = 0; $i < 32; $i++) {
            $this->told();
        }
        $first = $this->listed();
        $second = $this->listed(['before' => $first['olderCursor']]);

        $this->assertSame([30, 2, false], [count($first['notifications']), count($second['notifications']), $second['hasOlder']]);
        $this->assertCount(32, array_unique(array_column([...$first['notifications'], ...$second['notifications']], 'notificationId')));
        OpenPneServer::tool(ListNotificationsTool::class, ['before' => '2026-01-01T00:00:00+09:00|1'])->assertHasErrors(['That cursor does not read']);
    }
}
