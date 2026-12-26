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
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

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

                return ['reactor' => $reactor, 'outsider' => $outsider, 'target' => $target, 'path' => "/timeline/{$target->getKey()}/reactions", 'screen' => $target === $root ? route('timeline.show', $root) : route('timeline.show', ['timelinePost' => $root, 'reply' => $target->getKey()])];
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
    public function test_the_answer_is_json_or_the_page_the_form_was_on(string $surface): void
    {
        ['reactor' => $reactor, 'target' => $target, 'path' => $path, 'screen' => $screen] = $this->fixture($surface);
        $this->actingAs($reactor);
        $chips = ['reactions' => [['emoji' => self::HEART, 'count' => 1, 'mine' => true]]];

        // No Accept header, form-encoded, no respond: what a caller that never sent Accept always had.
        $this->post($path, ['emoji' => self::HEART])->assertOk()->assertExactJson($chips);
        // Modern: Accept JSON, and a respond=page alongside it still gets JSON.
        $this->postJson($path, ['emoji' => self::HEART, 'respond' => 'page'])->assertOk()->assertExactJson($chips);
        $this->post($path, ['emoji' => self::HEART, 'respond' => 'other'])->assertOk()->assertExactJson($chips);
        $this->post($path, ['emoji' => self::HEART, 'respond' => ['page']])->assertOk()->assertExactJson($chips);
        $this->postJson("{$path}/delete", ['emoji' => self::HEART])->assertOk()->assertExactJson(['reactions' => []]);

        // A page without a usable Referer is the item's own screen.
        $anchor = '#'.ReactionResponse::anchor($target);
        $this->post($path, ['emoji' => $this->like(), 'respond' => 'page'])->assertRedirect($screen.$anchor);
        $this->assertSame([$this->like()], $this->emojiOn($target));
        foreach (['https://elsewhere.example/diary/1', url('/').'.elsewhere.example/', 'javascript:alert(1)'] as $foreign) {
            $this->withHeader('Referer', $foreign)
                ->post("{$path}/delete", ['emoji' => $this->like(), 'respond' => 'page'])
                ->assertRedirect($screen.$anchor);
        }

        $page = url('/some/page?x=1');
        $this->withHeader('Referer', $page)
            ->post($path, ['emoji' => self::HEART, 'respond' => 'page'])
            ->assertRedirect($page.$anchor);
        $this->assertSame([self::HEART], $this->emojiOn($target));
        $this->withHeader('Referer', $page.'#like-elsewhere')
            ->post("{$path}/delete", ['emoji' => self::HEART, 'respond' => 'page'])
            ->assertRedirect($page.$anchor);
        $this->assertSame([], $this->emojiOn($target));
    }

    public function test_the_referer_is_this_site_by_the_root_its_links_use_not_the_scheme_php_saw(): void
    {
        // A site that forces https for its links while PHP sees http: the browser's Referer is https.
        ['reactor' => $reactor, 'target' => $target, 'path' => $path] = $this->fixture('diary');
        URL::forceScheme('https');
        $page = url('/diary/list?page=2');
        $this->assertStringStartsWith('https://', $page);

        $this->actingAs($reactor)->withHeader('Referer', $page)
            ->post(str_replace('https://', 'http://', url($path)), ['emoji' => self::HEART, 'respond' => 'page'])
            ->assertRedirect($page.'#'.ReactionResponse::anchor($target));
    }

    /** One who may not react finds nothing there; an emoji not offered lands back on the item without a word. */
    #[DataProvider('surfaces')]
    public function test_a_refused_page_form_writes_nothing(string $surface): void
    {
        ['reactor' => $reactor, 'outsider' => $outsider, 'target' => $target, 'path' => $path] = $this->fixture($surface);
        $page = url('/somewhere');
        $this->actingAs($reactor)->withHeader('Referer', $page)
            ->post($path, ['emoji' => 'not offered', 'respond' => 'page'])
            ->assertRedirect($page.'#'.ReactionResponse::anchor($target))
            ->assertSessionHasNoErrors();
        $this->actingAs($reactor)->withHeader('Referer', $page)
            ->post("{$path}/delete", ['emoji' => ['not', 'a', 'string'], 'respond' => 'page'])
            ->assertRedirect($page.'#'.ReactionResponse::anchor($target))
            ->assertSessionHasNoErrors();
        $this->actingAs($reactor)->postJson($path, ['emoji' => 'not offered', 'respond' => 'page'])->assertUnprocessable();
        $this->assertSame([], $this->emojiOn($target));

        $this->actingAs($reactor)->postJson($path, ['emoji' => $this->like()])->assertOk();

        $this->actingAs($outsider)->post($path, ['emoji' => self::HEART, 'respond' => 'page'])->assertNotFound();
        $this->actingAs($outsider)->post("{$path}/delete", ['emoji' => $this->like(), 'respond' => 'page'])->assertNotFound();
        $this->actingAs($outsider)->post($path, ['emoji' => 'not offered', 'respond' => 'page'])->assertNotFound();

        $this->assertSame([$this->like()], $this->emojiOn($target));
    }

    public function test_removing_takes_the_one_emoji_of_the_one_member(): void
    {
        ['reactor' => $reactor, 'target' => $target, 'path' => $path] = $this->fixture('diary');
        $this->actingAs($target->member)->postJson($path, ['emoji' => self::HEART])->assertOk();
        $this->actingAs($reactor)->postJson($path, ['emoji' => self::HEART])->assertOk();
        $this->postJson($path, ['emoji' => $this->like()])->assertOk();

        $this->postJson("{$path}/delete", ['emoji' => self::HEART])->assertOk();

        $this->assertEqualsCanonicalizing(
            [[$target->member_id, self::HEART], [$reactor->getKey(), $this->like()]],
            DB::table('reactions')->get()->map(fn (object $row): array => [$row->member_id, $row->emoji])->all(),
        );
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
