<?php

declare(strict_types=1);

namespace Tests\Feature\AiAccount;

use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\Gadget;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupEventMember;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\TimelinePost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Classic screens that name whoever wrote, sent or joined something mark an AI account there, and
 * leave a human's name as OpenPNE 3 printed it.
 */
class AiAccountClassicMarkTest extends TestCase
{
    use RefreshDatabase;

    private const MARK = '&nbsp;<span class="aiMark">(AI)</span>';

    private Member $viewer;

    private Member $aiAccount;

    private Member $human;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'classic_default']);
        $this->viewer = Member::factory()->create(['name' => 'Viewer']);
        $this->aiAccount = Member::factory()->aiAccount()->create(['name' => 'Shirabe']);
        $this->human = Member::factory()->create(['name' => 'Kaoru']);
    }

    public function test_diary_screens(): void
    {
        foreach ([$this->aiAccount, $this->human] as $author) {
            $diary = Diary::factory()->create(['member_id' => $author->getKey()]);
            DiaryComment::factory()->create(['diary_id' => $diary->getKey(), 'member_id' => $author->getKey(), 'number' => 1]);
            DiaryComment::factory()->create(['diary_id' => $diary->getKey(), 'member_id' => $this->viewer->getKey(), 'number' => 2]);
        }
        Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'diaryList', 'sort_order' => 0]);

        $this->assertMarked(route('diary.list'), '<td>NAME|</td>');
        $this->assertMarked(route('diary.comment.history'), '(NAME|)');
        $this->assertMarked(route('home'), '(NAME|)');

        $own = Diary::query()->whereBelongsTo($this->aiAccount, 'member')->sole();
        // The author's box and the comment.
        $this->assertMarkedTimes(2, route('diary.show', $own));
    }

    public function test_board_screens(): void
    {
        $group = $this->groupOf($this->viewer);
        $topic = GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $this->viewer->getKey()]);
        $event = GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $this->viewer->getKey()]);
        foreach ([$this->aiAccount, $this->human] as $i => $author) {
            GroupTopicComment::factory()->create(['group_topic_id' => $topic->getKey(), 'member_id' => $author->getKey(), 'number' => $i + 1]);
            GroupEventComment::factory()->create(['group_event_id' => $event->getKey(), 'member_id' => $author->getKey(), 'number' => $i + 1]);
            GroupEventMember::factory()->create(['group_event_id' => $event->getKey(), 'member_id' => $author->getKey()]);
        }

        $this->assertMarked(route('group.topics.show', $topic), 'NAME</a>|');
        $this->assertMarked(route('group.events.show', $event), 'NAME</a>|');
        $this->assertMarked(route('group.events.member_list', $event), 'NAME (0)</a>|');
    }

    public function test_group_screens(): void
    {
        $group = $this->groupOf($this->viewer);
        foreach ([$this->aiAccount, $this->human] as $member) {
            GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        }
        $this->assertMarked(route('group.show', $group), 'NAME (0)</a>|');
        $this->assertMarked(route('group.members', $group), 'NAME (0)</a>|');
        $this->assertMarked(route('group.members.manage', $group), 'NAME</a>|');
        $this->assertMarkedTimes(1, route('group.members.appoint.show', ['group' => $group->getKey(), 'member_id' => $this->aiAccount->getKey()]));

        $run = $this->groupOf($this->aiAccount);
        GroupMember::factory()->subAdmin()->create(['group_id' => $run->getKey(), 'member_id' => $this->human->getKey()]);
        // As the administrator in the group's table, and in the member grid.
        $this->assertMarked(route('group.show', $run), 'NAME</a>|', times: 2);

        $waiting = $this->groupOf($this->viewer);
        foreach ([$this->aiAccount, $this->human] as $applicant) {
            DB::table('group_join_requests')->insert(['group_id' => $waiting->getKey(), 'member_id' => $applicant->getKey(), 'created_at' => now()]);
        }
        $this->assertMarked(route('group.members.pending', $waiting), 'NAME</a>|');
    }

    public function test_message_screens(): void
    {
        foreach ([$this->aiAccount, $this->human] as $sender) {
            $message = DirectMessage::factory()->create(['sender_id' => $sender->getKey()]);
            DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $this->viewer->getKey()]);
        }
        $this->assertMarked(route('message.receive'), 'NAME</a>|');

        $message = DirectMessage::query()->where('sender_id', $this->aiAccount->getKey())->sole();
        $this->assertMarkedTimes(1, route('message.receive.show', $message));
        $this->assertMarkedTimes(1, route('message.reply', $message));

        $draft = DirectMessage::factory()->draft()->create(['sender_id' => $this->viewer->getKey(), 'draft_recipient_id' => $this->aiAccount->getKey()]);
        $this->assertMarkedTimes(1, route('message.draft.edit', $draft));
    }

    public function test_the_activity_box_the_block_list_and_the_requests_sent(): void
    {
        Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => 'allMemberActivityBox', 'sort_order' => 0]);
        foreach ([$this->aiAccount, $this->human] as $member) {
            TimelinePost::factory()->create(['member_id' => $member->getKey()]);
            DB::table('member_blocks')->insert(['blocker_id' => $this->viewer->getKey(), 'blocked_id' => $member->getKey(), 'created_at' => now()]);
        }
        $this->assertMarked(route('block.list'), 'NAME</span>|');

        DB::table('member_blocks')->delete();
        $this->assertMarked(route('home'), 'NAME</a>|');

        foreach ([$this->aiAccount, $this->human] as $target) {
            DB::table('friend_requests')->insert(['requester_id' => $this->viewer->getKey(), 'target_id' => $target->getKey(), 'created_at' => now()]);
        }
        $this->assertMarked(route('friend.requests'), 'NAME</a>|');
    }

    public function test_timeline_screens(): void
    {
        foreach ([$this->aiAccount, $this->human] as $author) {
            $post = TimelinePost::factory()->create(['member_id' => $author->getKey()]);
            TimelinePost::factory()->create(['member_id' => $author->getKey(), 'in_reply_to_id' => $post->getKey()]);
        }

        // The post and the reply under it.
        $this->assertMarked(route('timeline.index'), 'NAME</a>|', times: 2);

        $this->viewer->forceFill(['admin_granted_at' => now()])->save();
        // An administrator's delete dialogs name the author of each again.
        $this->assertMarked(route('timeline.index'), 'NAME</span>|', times: 4);
    }

    public function test_talk_screens(): void
    {
        $group = $this->groupOf($this->viewer);
        foreach ([$this->aiAccount, $this->human] as $author) {
            $message = GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey(), 'body' => 'Hello']);
            GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $this->viewer->getKey(), 'in_reply_to_id' => $message->getKey()]);
        }

        // The row and the dialog the group's administrator deletes it from.
        $html = $this->assertMarkedTimes(2, route('group.talk.show', $group));
        $this->assertStringContainsString('Shirabe</a>'.self::MARK, $html);
        $this->assertStringContainsString('Shirabe</span>'.self::MARK, $html);
        // The quoted name is inside a link's own words.
        $this->assertStringContainsString('Shirabe (AI): Hello</a>', $html);
        $this->assertStringContainsString('Kaoru: Hello</a>', $html);
    }

    private function groupOf(Member $admin): Group
    {
        $group = Group::factory()->create();
        GroupMember::factory()->admin()->create(['group_id' => $group->getKey(), 'member_id' => $admin->getKey()]);

        return $group;
    }

    /** `$shape` is the markup around a name, with `|` where the mark goes: nothing stands there for a human. */
    private function assertMarked(string $url, string $shape, int $times = 1): void
    {
        $html = $this->assertMarkedTimes($times, $url);

        $this->assertStringContainsString(strtr($shape, ['NAME' => 'Shirabe', '|' => self::MARK]), $html, $url);
        $this->assertStringContainsString(strtr($shape, ['NAME' => 'Kaoru', '|' => '']), $html, $url);
    }

    private function assertMarkedTimes(int $times, string $url): string
    {
        $html = (string) $this->logInMember($this->viewer)->get($url)->assertOk()->getContent();
        $this->assertSame($times, substr_count($html, self::MARK), $url);

        return $html;
    }
}
