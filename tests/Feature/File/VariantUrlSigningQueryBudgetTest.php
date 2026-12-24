<?php

namespace Tests\Feature\File;

use App\Features\Group\GroupRole;
use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\GroupTalkPermissions;
use App\Features\GroupTalk\Queries\GroupTalkMessages;
use App\Features\GroupTalk\Serializers\GroupMessageSerializer;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Timeline\Actions\CreateTimelinePost;
use App\Features\Timeline\Data\TimelinePostFormData;
use App\Files\FileUploader;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\Member;
use App\Models\MemberImage;
use App\Models\Sticker;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VariantUrlSigningQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir().'/openpne-signing-budget-'.bin2hex(random_bytes(6));
        mkdir($this->storage.'/framework', 0777, true);
        $this->app->useStoragePath($this->storage);
        Storage::fake('image_cache');
        config(['openpne.surface_mode' => 'modern_only', 'app.url' => 'http://localhost']);
        // The URLs a page draws take their host from here, whatever APP_URL the developer's .env holds.
        URL::forceRootUrl('http://localhost');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->storage));

        parent::tearDown();
    }

    /**
     * Every message has its own author with an avatar and answers the one before it, so a query an
     * author, a picture or a reply parent would each show as a difference between the two lengths.
     */
    public function test_signing_a_talk_page_costs_a_fixed_number_of_queries_whatever_its_length(): void
    {
        [$viewer, $group] = $this->talk(messages: 4);
        $short = $this->signingCost($viewer, "/groups/{$group->getKey()}/talk");

        [$viewer, $group] = $this->talk(messages: 12);
        $long = $this->signingCost($viewer, "/groups/{$group->getKey()}/talk");

        $this->assertSame($short, $long);
        $this->assertLessThanOrEqual(3, $long);
    }

    public function test_signing_a_list_of_members_costs_a_fixed_number_of_queries_whatever_its_length(): void
    {
        $viewer = $this->members(5)[0];
        $short = $this->signingCost($viewer, '/member/search');

        $this->members(10);
        $long = $this->signingCost($viewer, '/member/search');

        $this->assertSame($short, $long);
        $this->assertLessThanOrEqual(3, $long);
    }

    /** The sidebar's rooms are signed on every page. */
    public function test_signing_the_sidebar_rooms_costs_a_fixed_number_of_queries_however_many_there_are(): void
    {
        $viewer = Member::factory()->create();
        $this->joinPicturedGroups($viewer, 2);
        $few = $this->signingCost($viewer, '/dashboard');

        $this->joinPicturedGroups($viewer, 6);
        $many = $this->signingCost($viewer, '/dashboard');

        $this->assertSame($few, $many);
    }

    public function test_signing_the_faces_of_a_group_page_costs_a_fixed_number_of_queries_however_many_there_are(): void
    {
        $costs = [];
        foreach ([3, 9] as $count) {
            $members = $this->members($count);
            $group = Group::factory()->create();
            foreach ($members as $member) {
                GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
            }
            $costs[] = $this->signingCost($members[0], "/groups/{$group->getKey()}");
        }

        $this->assertSame($costs[0], $costs[1]);
    }

    public function test_signing_the_friends_and_groups_of_a_profile_costs_a_fixed_number_of_queries_however_many_there_are(): void
    {
        $costs = [];
        foreach ([2, 6] as $count) {
            $viewer = Member::factory()->create();
            $owner = Member::factory()->create();
            foreach ($this->members($count) as $friend) {
                DB::table('friendships')->insert([
                    ['member_id' => $owner->getKey(), 'friend_id' => $friend->getKey(), 'created_at' => now()],
                    ['member_id' => $friend->getKey(), 'friend_id' => $owner->getKey(), 'created_at' => now()],
                ]);
            }
            $this->joinPicturedGroups($owner, $count);
            $costs[] = $this->signingCost($viewer, "/member/{$owner->getKey()}");
        }

        $this->assertSame($costs[0], $costs[1]);
    }

    /** Every row is another member's with an avatar and a picture, on both surfaces. */
    #[DataProvider('surfaces')]
    public function test_signing_the_timeline_costs_a_fixed_number_of_queries_whatever_its_length(string $surface): void
    {
        config(['openpne.surface_mode' => $surface]);
        $costs = [];
        foreach ([3, 6] as $count) {
            foreach ($this->members($count) as $viewer) {
                app(CreateTimelinePost::class)($viewer, new TimelinePostFormData(body: 'hello', visibility: Visibility::Members), UploadedFile::fake()->image('p.png', 240, 120));
            }
            $costs[] = $this->signingCost($viewer, '/timeline');
        }

        $this->assertSame($costs[0], $costs[1]);
    }

    /** @return list<array{string}> */
    public static function surfaces(): array
    {
        return [['modern_only'], ['classic_only']];
    }

    /** Offered in the composer, sent in the rows and listed for the managers, in a room whose every file asks for the membership. */
    public function test_signing_picture_stickers_costs_a_fixed_number_of_queries_however_many_there_are(): void
    {
        $viewer = Member::factory()->create();
        $other = Member::factory()->create();
        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly]);
        GroupMember::factory()->admin()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey()]);

        $costs = [];
        foreach ([2, 6] as $count) {
            foreach (range(1, $count) as $ignored) {
                $site = Sticker::factory()->create();
                $ours = Sticker::factory()->create(['group_id' => $group->getKey()]);
                GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $viewer->getKey(), 'sticker_id' => $ours->getKey()]);
                $message = DirectMessage::factory()->create(['sender_id' => $other->getKey(), 'sticker_id' => $site->getKey()]);
                DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $viewer->getKey()]);
            }

            config(['openpne.surface_mode' => 'modern_only']);
            $cost = [];
            foreach (["/groups/{$group->getKey()}/talk", "/groups/{$group->getKey()}/talk/messages", "/groups/{$group->getKey()}/stickers", "/messages/{$other->getKey()}"] as $url) {
                $cost[$url] = $this->signingCost($viewer, $url);
            }
            config(['openpne.surface_mode' => 'classic_only']);
            $cost['classic talk'] = $this->signingCost($viewer, "/groups/{$group->getKey()}/talk");
            $costs[] = $cost;
        }

        $this->assertSame($costs[0], $costs[1]);
    }

    /** A page's older half arrives without the messages it answers, so the answered one is known only as a parent. */
    public function test_a_reply_parent_outside_the_page_is_signed_without_being_read_again(): void
    {
        [$viewer, $group] = $this->talk(messages: 2);
        config(['openpne.images.fast_path' => true]);
        $this->actingAs($viewer);
        request()->setLaravelSession($this->app['session.store']);

        [$parent, $reply] = GroupMessage::query()->with(GroupTalkMessages::WITH)->orderBy('id')->get()->all();
        DB::enableQueryLog();
        $row = GroupMessageSerializer::message($reply, GroupTalkPermissions::for($group, $viewer), [], [(int) $parent->getKey() => $parent]);
        $read = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertStringContainsString('s=', (string) $row['inReplyTo']['thumbnailUrl']);
        $this->assertSame([], array_values(array_filter($read, fn (string $sql): bool => preg_match('/from\W+group_messages\b/', $sql) === 1)));
    }

    /** Queries the page takes with the fast path on, less the same page with it off. */
    private function signingCost(Member $viewer, string $url): int
    {
        $counts = [];

        // Off once more first, unmeasured, so neither measured request pays for a cold cache.
        foreach ([null, false, true] as $on) {
            config(['openpne.images.fast_path' => (bool) $on]);
            $this->app->forgetScopedInstances();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $page = $this->actingAs($viewer)->get($url)->assertOk();
            $counts[(int) $on] = count(DB::getQueryLog());
            DB::disableQueryLog();

            $this->assertSame((bool) $on, preg_match('/v=[0-9a-f]{8}(?:&amp;|&|\\\\u0026)s=[A-Za-z0-9_-]{22}/', (string) $page->getContent()) === 1);
        }

        return $counts[1] - $counts[0];
    }

    /** @return array{Member, Group} */
    private function talk(int $messages): array
    {
        $members = $this->members($messages);
        $group = Group::factory()->create();
        $post = app(CreateGroupMessage::class);
        $previous = null;

        foreach ($members as $i => $member) {
            GroupMember::query()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey(), 'role' => $i === 0 ? GroupRole::Admin : GroupRole::Member]);
            $previous = $post($member, $group, "m{$i}", [], [UploadedFile::fake()->image("a{$i}.png", 240, 120), UploadedFile::fake()->image("b{$i}.png", 240, 120)], inReplyTo: $previous);
        }

        return [$members[0], $group];
    }

    private function joinPicturedGroups(Member $member, int $count): void
    {
        foreach (range(1, $count) as $ignored) {
            $group = Group::factory()->create();
            $image = app(FileUploader::class)->store(UploadedFile::fake()->image('g.png', 240, 120), 'group', (int) $group->getKey());
            $group->update(['file_id' => $image->getKey()]);
            GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        }
    }

    /** @return list<Member> each with an avatar */
    private function members(int $count): array
    {
        $members = Member::factory()->count($count)->create()->all();

        foreach ($members as $member) {
            $avatar = app(FileUploader::class)->store(UploadedFile::fake()->image('me.png', 240, 120), 'member', (int) $member->getKey());
            MemberImage::factory()->create(['member_id' => $member->getKey(), 'file_id' => $avatar->getKey()]);
        }

        return $members;
    }
}
