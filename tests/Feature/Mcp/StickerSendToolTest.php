<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\GroupTopic\TopicReadAccess;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\ListStickersTool;
use App\Mcp\Tools\SendStickerTool;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\Sticker;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;

class StickerSendToolTest extends McpTestCase
{
    private const REFUSED = 'No such place — or it is not yours to write in.';

    private Group $group;

    private Member $me;

    private Member $other;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([Feature::Stickers, Feature::GroupEvent, Feature::Timeline, Feature::DirectMessage] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
        $this->setSnsSetting(SnsSettingKey::TimelinePostingEnabled, true);
        $this->setSnsSetting(SnsSettingKey::StickerLooks, ['pop', 'seal']);

        $this->group = $this->group(TopicReadAccess::MembersOnly);
        $this->me = $this->memberOf($this->group);
        $this->other = $this->memberOf($this->group);
        $this->acting($this->me);
    }

    private function acting(Member $member, bool $messages = true): void
    {
        Sanctum::actingAs($member, McpAbilities::granted(readOnly: false, messages: $messages));
    }

    private function send(string $to, Model|int $id, array $sticker): TestResponse
    {
        return OpenPneServer::tool(SendStickerTool::class, ['to' => $to, 'to_id' => $id instanceof Model ? $id->getKey() : $id, ...$sticker]);
    }

    private function place(string $to): Model
    {
        return match ($to) {
            'diary' => Diary::factory()->create(['member_id' => $this->other->getKey(), 'visibility' => Visibility::Members]),
            'timeline-post' => TimelinePost::factory()->create(['member_id' => $this->other->getKey(), 'visibility' => Visibility::Members]),
            'topic' => GroupTopic::factory()->create(['group_id' => $this->group->getKey()]),
            'event' => GroupEvent::factory()->create(['group_id' => $this->group->getKey(), 'open_date' => today()->addWeek()]),
            'talk-room' => $this->group,
            'direct-message' => $this->other,
        };
    }

    /** @return array<string, array{string, class-string<Model>, string|null, bool}> */
    public static function places(): array
    {
        return [
            'diary' => ['diary', DiaryComment::class, 'diary-comment', false],
            'timeline post' => ['timeline-post', TimelinePost::class, 'timeline-post', false],
            'topic' => ['topic', GroupTopicComment::class, 'topic-comment', true],
            'event' => ['event', GroupEventComment::class, 'event-comment', true],
            'talk' => ['talk-room', GroupMessage::class, 'talk-message', true],
            'direct message' => ['direct-message', DirectMessage::class, null, false],
        ];
    }

    /** @param  class-string<Model>  $made */
    #[DataProvider('places')]
    public function test_words_and_pictures_are_sent_as_the_screen_sends_them(string $to, string $made, ?string $as, bool $inGroup): void
    {
        $place = $this->place($to);
        $picture = Sticker::factory()->create(['name' => 'Cat']);
        $ofGroup = Sticker::factory()->create(['name' => 'Ours', 'group_id' => $this->group->getKey()]);

        $this->send($to, $place, ['words' => ' Thanks ', 'look' => 'seal'])
            ->assertStructuredContent(fn ($json) => $json
                ->where('sent.postType', $as)->where('sent.body', 'Thanks')->where('sent.sticker', 'words')->etc());
        $row = $made::query()->latest('id')->firstOrFail();
        $this->assertSame(['Thanks', 'seal', null, $this->me->getKey()], [$row->body, $row->sticker, $row->sticker_id, $row->member_id ?? $row->sender_id]);

        $this->send($to, $place, ['picture_id' => $picture->getKey()])
            ->assertStructuredContent(fn ($json) => $json->where('sent.body', 'Cat')->where('sent.sticker', 'picture')->etc());
        $this->assertSame([$picture->getKey(), null], [$made::query()->latest('id')->firstOrFail()->sticker_id, $made::query()->latest('id')->firstOrFail()->sticker]);

        $before = $made::query()->count();
        $sent = $this->send($to, $place, ['picture_id' => $ofGroup->getKey()]);
        $inGroup ? $sent->assertOk() : $sent->assertHasErrors();
        $this->assertSame($before + (int) $inGroup, $made::query()->count());
    }

    /** @return array<string, array{string, class-string<Model>}> */
    public static function made(): array
    {
        return array_map(fn (array $place): array => array_slice($place, 0, 2), self::places());
    }

    /** @param  class-string<Model>  $made */
    #[DataProvider('made')]
    public function test_who_may_not_write_there_learns_nothing_of_the_pictures(string $to, string $made): void
    {
        $place = match ($to) {
            'diary' => Diary::factory()->create(['member_id' => $this->other->getKey(), 'visibility' => Visibility::Private]),
            'timeline-post' => TimelinePost::factory()->create(['member_id' => $this->other->getKey(), 'visibility' => Visibility::Private]),
            'direct-message' => $this->me,
            default => $this->place($to),
        };
        if (in_array($to, ['topic', 'event', 'talk-room'], true)) {
            $this->acting(Member::factory()->create());
        }
        $before = $made::query()->count();
        $ofGroup = Sticker::factory()->create(['group_id' => $this->group->getKey()]);

        foreach ([['words' => 'Hi', 'look' => 'pop'], ['picture_id' => $ofGroup->getKey()], ['picture_id' => 999999]] as $sticker) {
            $this->send($to, $place, $sticker)->assertHasErrors([self::REFUSED]);
            $this->send($to, 999999, $sticker)->assertHasErrors([self::REFUSED]);
        }
        $this->assertSame($before, $made::query()->count());
    }

    /** @param  array<string, mixed>  $sticker */
    #[DataProvider('unusable')]
    public function test_what_cannot_be_a_sticker_is_refused_and_not_sent_as_words(array $sticker): void
    {
        $this->send('talk-room', $this->group, $sticker)->assertHasErrors();
        $this->assertSame(0, GroupMessage::query()->count());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unusable(): array
    {
        return [
            'nothing' => [[]],
            'no look' => [['words' => 'Hi']],
            'a look the site does not offer' => [['words' => 'Hi', 'look' => 'neon']],
            'no such look' => [['words' => 'Hi', 'look' => 'picture:1']],
            'too long' => [['words' => str_repeat('あ', 13), 'look' => 'pop']],
            'two lines' => [['words' => "a\nb", 'look' => 'pop']],
            'two lines by a carriage return' => [['words' => "a\rb", 'look' => 'pop']],
            'only spaces' => [['words' => '  ', 'look' => 'pop']],
            'a list' => [['words' => ['a'], 'look' => 'pop']],
        ];
    }

    public function test_a_picture_goes_without_words_and_one_switched_off_does_not_go(): void
    {
        $picture = Sticker::factory()->create();
        $this->send('talk-room', $this->group, ['picture_id' => $picture->getKey(), 'words' => 'Hi', 'look' => 'pop'])->assertHasErrors();
        $picture->forceFill(['is_enabled' => false])->save();
        $this->send('talk-room', $this->group, ['picture_id' => $picture->getKey()])->assertHasErrors(['list-stickers']);
        $this->assertSame(0, GroupMessage::query()->count());
    }

    public function test_an_ai_account_opens_no_conversation_with_one(): void
    {
        $ai = Member::factory()->aiAccount($this->other)->create();
        $this->acting($ai);

        $this->send('direct-message', $this->me, ['words' => 'Hi', 'look' => 'pop'])->assertHasErrors([self::REFUSED]);
        $this->send('direct-message', $this->other, ['words' => 'Hi', 'look' => 'pop'])->assertOk();
    }

    public function test_a_connection_without_the_messages_is_not_offered_them(): void
    {
        $this->acting($this->me, messages: false);

        $this->send('direct-message', $this->other, ['words' => 'Hi', 'look' => 'pop'])->assertHasErrors();
        $this->assertSame(0, DirectMessage::query()->count());
        $this->send('talk-room', $this->group, ['words' => 'Hi', 'look' => 'pop'])->assertOk();
    }

    public function test_the_messages_share_the_budget_of_direct_messages(): void
    {
        config(['openpne.throttle.direct_message' => 1]);

        $this->send('direct-message', $this->other, ['words' => 'Hi', 'look' => 'pop'])->assertOk();
        $this->send('direct-message', $this->other, ['words' => 'Hi', 'look' => 'pop'])->assertHasErrors();
        $this->assertSame(1, DirectMessage::query()->count());
    }

    public function test_the_suggested_words_are_in_the_members_language(): void
    {
        $this->me->forceFill(['locale' => 'en'])->save();

        OpenPneServer::tool(ListStickersTool::class)->assertStructuredContent(fn ($json) => $json->where('suggestedWords.1', 'Thanks')->etc());
        $this->assertSame('ja', app()->getLocale());
    }

    public function test_a_diary_deleted_meanwhile_answers_as_one_that_is_not_there(): void
    {
        $diary = $this->place('diary');
        Diary::retrieved(fn (Diary $read) => DB::table('diaries')->where('id', $read->getKey())->delete());

        try {
            $this->send('diary', $diary, ['words' => 'Hi', 'look' => 'pop'])->assertHasErrors([self::REFUSED]);
        } finally {
            Event::forget('eloquent.retrieved: '.Diary::class);
        }
    }

    public function test_neither_tool_is_there_while_the_unit_is_off(): void
    {
        $this->setSnsSetting(Feature::Stickers->settingKey(), false);

        $this->send('talk-room', $this->group, ['words' => 'Hi', 'look' => 'pop'])->assertHasErrors();
        OpenPneServer::tool(ListStickersTool::class)->assertHasErrors();
    }

    public function test_the_list_gives_the_sites_and_a_groups_to_who_may_read_it(): void
    {
        $site = Sticker::factory()->create(['name' => 'Cat']);
        $ours = Sticker::factory()->create(['name' => 'Ours', 'group_id' => $this->group->getKey()]);

        OpenPneServer::tool(ListStickersTool::class)->assertStructuredContent(fn ($json) => $json
            ->where('pictures', [['pictureId' => $site->getKey(), 'name' => 'Cat']])
            ->where('groupPictures', [])
            ->where('looks', ['pop', 'seal'])
            ->etc());
        OpenPneServer::tool(ListStickersTool::class, ['group_id' => $this->group->getKey()])->assertStructuredContent(fn ($json) => $json
            ->where('groupPictures', [['pictureId' => $ours->getKey(), 'name' => 'Ours']])
            ->etc());

        $this->acting(Member::factory()->create());
        foreach ([$this->group->getKey(), 999999] as $id) {
            OpenPneServer::tool(ListStickersTool::class, ['group_id' => $id])->assertHasErrors(['No such group']);
        }
    }
}
