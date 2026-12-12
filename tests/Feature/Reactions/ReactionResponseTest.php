<?php

namespace Tests\Feature\Reactions;

use App\Features\Reactions\ReactionResponse;
use App\Features\Reactions\ReactionVocabulary;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\SnsSettingKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Every reaction route answers JSON unless a Classic form or script asks otherwise by name. */
class ReactionResponseTest extends TestCase
{
    use RefreshDatabase;

    private const HEART = "\u{2764}\u{FE0F}";

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
    }

    /** @return array<string, array{string}> */
    public static function surfaces(): array
    {
        return [
            'diary' => ['diary'],
            'diary comment' => ['diaryComment'],
            'timeline post' => ['timelinePost'],
            'timeline reply' => ['timelineReply'],
            'topic' => ['topic'],
            'topic comment' => ['topicComment'],
            'event' => ['event'],
            'event comment' => ['eventComment'],
            'talk message' => ['talk'],
        ];
    }

    /**
     * The reactor is allowed to write; the outsider may read the content's screen or not, but may not react.
     *
     * @return array{reactor: Member, outsider: Member, target: Model, path: string, screen: string}
     */
    private function fixture(string $surface): array
    {
        $reactor = Member::factory()->create();
        $outsider = Member::factory()->create();
        $author = Member::factory()->create();

        switch ($surface) {
            case 'diary':
            case 'diaryComment':
                $diary = Diary::factory()->friends()->create(['member_id' => $author->getKey()]);
                $this->befriend($author, $reactor);
                $target = $surface === 'diary' ? $diary : DiaryComment::factory()->create(['diary_id' => $diary->getKey(), 'member_id' => $author->getKey()]);
                $path = $surface === 'diary' ? "/diary/{$diary->getKey()}/reactions" : "/diary/comment/{$target->getKey()}/reactions";

                return ['reactor' => $reactor, 'outsider' => $outsider, 'target' => $target, 'path' => $path, 'screen' => route('diary.show', $diary)];
            case 'timelinePost':
            case 'timelineReply':
                $root = TimelinePost::factory()->friends()->create(['member_id' => $author->getKey()]);
                $this->befriend($author, $reactor);
                $target = $surface === 'timelinePost' ? $root : TimelinePost::factory()->replyTo($root)->create(['member_id' => $author->getKey()]);

                return ['reactor' => $reactor, 'outsider' => $outsider, 'target' => $target, 'path' => "/timeline/{$target->getKey()}/reactions", 'screen' => route('timeline.show', $root)];
            case 'topic':
            case 'topicComment':
            case 'event':
            case 'eventComment':
                // A public board: the outsider reads it but cannot comment, so cannot react.
                $group = Group::factory()->create();
                $this->join($group, $author);
                $this->join($group, $reactor);
                $isTopic = str_starts_with($surface, 'topic');
                $body = $isTopic
                    ? GroupTopic::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()])
                    : GroupEvent::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);
                $target = match ($surface) {
                    'topicComment' => GroupTopicComment::factory()->create(['group_topic_id' => $body->getKey(), 'member_id' => $author->getKey()]),
                    'eventComment' => GroupEventComment::factory()->create(['group_event_id' => $body->getKey(), 'member_id' => $author->getKey()]),
                    default => $body,
                };
                $board = $isTopic ? 'topics' : 'events';
                $comments = $target === $body ? '' : '/comments';

                return [
                    'reactor' => $reactor, 'outsider' => $outsider, 'target' => $target,
                    'path' => "/{$board}{$comments}/{$target->getKey()}/reactions",
                    'screen' => route($isTopic ? 'group.topics.show' : 'group.events.show', $body),
                ];
            default:
                $group = Group::factory()->create();
                $this->join($group, $author);
                $this->join($group, $reactor);
                $message = GroupMessage::factory()->create(['group_id' => $group->getKey(), 'member_id' => $author->getKey()]);

                return [
                    'reactor' => $reactor, 'outsider' => $outsider, 'target' => $message,
                    'path' => "/groups/{$group->getKey()}/talk/messages/{$message->getKey()}/reactions",
                    'screen' => route('group.talk.show', ['group' => $group, 'm' => $message->getKey()]),
                ];
        }
    }

    #[DataProvider('surfaces')]
    public function test_a_page_form_adds_and_removes_and_lands_back_on_the_item(string $surface): void
    {
        ['reactor' => $reactor, 'target' => $target, 'path' => $path] = $this->fixture($surface);
        $page = url('/some/page?x=1');
        $anchor = '#'.ReactionResponse::anchor($target);

        $this->actingAs($reactor)->withHeader('Referer', $page)
            ->post($path, ['emoji' => self::HEART, 'respond' => 'page'])
            ->assertRedirect($page.$anchor);
        $this->assertSame([self::HEART], $this->emojiOn($target));

        $this->actingAs($reactor)->withHeader('Referer', $page)
            ->post("{$path}/delete", ['emoji' => self::HEART, 'respond' => 'page'])
            ->assertRedirect($page.$anchor);
        $this->assertSame([], $this->emojiOn($target));
    }

    #[DataProvider('surfaces')]
    public function test_a_page_answer_without_a_usable_referer_goes_to_the_items_screen(string $surface): void
    {
        ['reactor' => $reactor, 'target' => $target, 'path' => $path, 'screen' => $screen] = $this->fixture($surface);
        $anchor = '#'.ReactionResponse::anchor($target);

        $this->actingAs($reactor)
            ->post($path, ['emoji' => $this->like(), 'respond' => 'page'])
            ->assertRedirect($screen.$anchor);
        foreach (['https://elsewhere.example/diary/1', url('/').'.elsewhere.example/', 'javascript:alert(1)'] as $foreign) {
            $this->actingAs($reactor)->withHeader('Referer', $foreign)
                ->post("{$path}/delete", ['emoji' => $this->like(), 'respond' => 'page'])
                ->assertRedirect($screen.$anchor);
        }
    }

    #[DataProvider('surfaces')]
    public function test_json_is_the_answer_unless_a_page_is_asked_for_by_name(string $surface): void
    {
        ['reactor' => $reactor, 'target' => $target, 'path' => $path] = $this->fixture($surface);
        $chips = ['reactions' => [['emoji' => self::HEART, 'count' => 1, 'mine' => true]]];

        // No Accept header, form-encoded, no respond: what a caller that never sent Accept always had.
        $this->actingAs($reactor)->post($path, ['emoji' => self::HEART])->assertOk()->assertExactJson($chips);
        // Modern: Accept JSON, and a respond=page alongside it still gets JSON.
        $this->actingAs($reactor)->postJson($path, ['emoji' => self::HEART, 'respond' => 'page'])->assertOk()->assertExactJson($chips);
        $this->actingAs($reactor)->post($path, ['emoji' => self::HEART, 'respond' => 'other'])->assertOk()->assertExactJson($chips);
        $this->actingAs($reactor)->post($path, ['emoji' => self::HEART, 'respond' => ['page']])->assertOk()->assertExactJson($chips);
        $this->actingAs($reactor)->postJson("{$path}/delete", ['emoji' => self::HEART])->assertOk()->assertExactJson(['reactions' => []]);
    }

    #[DataProvider('surfaces')]
    public function test_a_refused_page_form_is_the_same_not_found_and_writes_nothing(string $surface): void
    {
        ['reactor' => $reactor, 'outsider' => $outsider, 'target' => $target, 'path' => $path] = $this->fixture($surface);
        $this->actingAs($reactor)->postJson($path, ['emoji' => $this->like()])->assertOk();

        $this->actingAs($outsider)->post($path, ['emoji' => self::HEART, 'respond' => 'page'])->assertNotFound();
        $this->actingAs($outsider)->post("{$path}/delete", ['emoji' => $this->like(), 'respond' => 'page'])->assertNotFound();
        $this->actingAs($outsider)->post($path, ['emoji' => 'not offered', 'respond' => 'page'])->assertNotFound();

        $this->assertSame([$this->like()], $this->emojiOn($target));
    }

    #[DataProvider('surfaces')]
    public function test_an_invalid_page_form_lands_back_on_the_item_and_writes_nothing(string $surface): void
    {
        ['reactor' => $reactor, 'target' => $target, 'path' => $path] = $this->fixture($surface);
        $page = url('/somewhere');

        $this->actingAs($reactor)->withHeader('Referer', $page)
            ->post($path, ['emoji' => 'not offered', 'respond' => 'page'])
            ->assertRedirect($page.'#'.ReactionResponse::anchor($target))
            ->assertSessionHasNoErrors();
        $this->actingAs($reactor)->postJson($path, ['emoji' => 'not offered', 'respond' => 'page'])->assertUnprocessable();

        $this->assertSame([], $this->emojiOn($target));
    }

    #[DataProvider('surfaces')]
    public function test_the_reactor_list_is_a_fragment_only_for_the_classic_marker(string $surface): void
    {
        ['reactor' => $reactor, 'target' => $target, 'path' => $path] = $this->fixture($surface);
        $this->actingAs($reactor)->postJson($path, ['emoji' => self::HEART])->assertOk();

        $fragment = $this->actingAs($reactor)->get("{$path}?fragment=classic")
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $this->assertStringContainsString('private', (string) $fragment->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $fragment->headers->get('Cache-Control'));
        $fragment->assertSee(self::HEART, false)
            ->assertSee(route('member.profile.show', $reactor), false)
            ->assertSee(e($reactor->name), false)
            ->assertDontSee('<script', false);

        foreach (['', '?fragment=json', '?fragment[]=classic', '?fragment=Classic'] as $query) {
            $this->actingAs($reactor)->get("{$path}{$query}")
                ->assertOk()
                ->assertJsonPath('groups.0.emoji', self::HEART)
                ->assertJsonPath('groups.0.members.0.id', $reactor->getKey());
        }
    }

    public function test_past_the_cap_the_fragment_counts_the_rest(): void
    {
        $member = Member::factory()->create();
        $groups = [['emoji' => self::HEART, 'count' => 3, 'members' => [['id' => $member->getKey(), 'name' => $member->name, 'imageUrl' => null, 'avatarColor' => null, 'isAi' => false]]]];

        $html = view('reactions._classic-reactors', ['groups' => $groups])->render();

        $this->assertStringContainsString(e(__('and :count more', ['count' => 2])), $html);
    }

    private function like(): string
    {
        return ReactionVocabulary::LIKE;
    }

    /** @return list<string> */
    private function emojiOn(Model $target): array
    {
        return DB::table('reactions')
            ->where('reactable_type', $target->getMorphClass())
            ->where('reactable_id', $target->getKey())
            ->orderBy('id')
            ->pluck('emoji')
            ->map(fn ($emoji): string => (string) $emoji)
            ->all();
    }

    private function join(Group $group, Member $member): void
    {
        GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
    }

    private function befriend(Member $a, Member $b): void
    {
        DB::table('friendships')->insert([
            ['member_id' => $a->getKey(), 'friend_id' => $b->getKey(), 'created_at' => now()],
            ['member_id' => $b->getKey(), 'friend_id' => $a->getKey(), 'created_at' => now()],
        ]);
    }
}
