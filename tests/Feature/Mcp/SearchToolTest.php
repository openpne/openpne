<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Search\Data\SearchPage;
use App\Features\Search\Queries\SearchEntries;
use App\Features\Search\SearchKind;
use App\Features\Search\Serializers\McpSearchSerializer;
use App\Mcp\McpAbilities;
use App\Mcp\Servers\OpenPneServer;
use App\Mcp\Tools\SearchTool;
use App\Models\Diary;
use App\Models\DirectMessage;
use App\Models\DirectMessageRecipient;
use App\Models\Group;
use App\Models\GroupCalendarEntry;
use App\Models\GroupEvent;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\Stream\StreamCursor;
use App\Support\Visibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

class SearchToolTest extends McpTestCase
{
    private Group $group;

    private Member $me;

    private Member $other;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([Feature::GroupEvent, Feature::Timeline, Feature::DirectMessage] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
        $this->group = $this->group(TopicReadAccess::Everyone);
        $this->me = $this->memberOf($this->group);
        $this->other = $this->memberOf($this->group);
        Sanctum::actingAs($this->me, McpAbilities::granted(readOnly: true));
    }

    private function search(string $kind, mixed $keyword = 'harbour', array $more = []): TestResponse
    {
        return OpenPneServer::tool(SearchTool::class, ['kind' => $kind, 'keyword' => $keyword, ...$more]);
    }

    /** @param  list<int>  $ids */
    private function assertFound(string $kind, array $ids, ?callable $more = null): void
    {
        $this->search($kind)->assertOk()->assertStructuredContent(function (AssertableJson $json) use ($ids, $more): void {
            $this->assertSame($ids, array_column($json->toArray()['results'], 'id'));
            $more === null || $more($json->toArray()['results'][0]);
            $json->etc();
        });
    }

    public function test_each_kind_finds_what_the_member_may_read_and_nothing_else(): void
    {
        $words = 'By the harbour';
        $diary = Diary::factory()->create(['member_id' => $this->other->getKey(), 'visibility' => Visibility::Members, 'title' => 'Walk', 'body' => $words]);
        Diary::factory()->create(['member_id' => $this->other->getKey(), 'visibility' => Visibility::Private, 'body' => $words]);
        $post = TimelinePost::factory()->create(['member_id' => $this->other->getKey(), 'visibility' => Visibility::Members, 'body' => $words]);
        TimelinePost::factory()->create(['member_id' => $this->other->getKey(), 'visibility' => Visibility::Private, 'body' => $words]);
        $foreign = $this->group(TopicReadAccess::MembersOnly);
        $topic = GroupTopic::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->other->getKey(), 'body' => $words]);
        GroupTopic::factory()->create(['group_id' => $foreign->getKey(), 'body' => $words]);
        $event = GroupEvent::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => null, 'body' => $words]);
        GroupEvent::factory()->create(['group_id' => $foreign->getKey(), 'body' => $words]);
        $said = $this->say($this->group, $this->other, $words);
        $this->say($foreign, $this->other, $words);
        $planned = GroupCalendarEntry::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->other->getKey(), 'title' => 'Walk', 'place' => 'Harbour', 'note' => null, 'start_date' => '2027-01-09', 'end_date' => '2027-01-09']);
        GroupCalendarEntry::factory()->create(['group_id' => $foreign->getKey(), 'title' => $words]);
        $named = Group::factory()->create(['name' => 'Harbour club', 'description' => 'We walk']);
        $message = DirectMessage::factory()->create(['sender_id' => $this->other->getKey(), 'subject' => null, 'body' => $words]);
        DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $this->me->getKey()]);
        $theirs = DirectMessage::factory()->create(['sender_id' => $this->other->getKey(), 'subject' => null, 'body' => $words]);
        DirectMessageRecipient::factory()->create(['direct_message_id' => $theirs->getKey(), 'recipient_id' => Member::factory()->create()->getKey()]);

        $by = fn (?Member $author): callable => fn (array $row) => $this->assertSame([$author?->getKey(), $author?->name], [$row['authorId'], $row['authorName']]);
        $this->assertFound('diary', [$diary->getKey()], fn (array $row) => $this->assertSame(['Walk', $words], [$row['title'], $row['excerpt']]));
        $this->assertFound('timeline', [$post->getKey()], $by($this->other));
        $this->assertFound('topic', [$topic->getKey()], fn (array $row) => $this->assertSame([$this->group->getKey(), $this->other->getKey()], [$row['groupId'], $row['authorId']]));
        $this->assertFound('event', [$event->getKey()], $by(null));
        $this->assertFound('calendar', [$planned->getKey()], fn (array $row) => $this->assertSame(['Walk', 'Harbour', '2027-01-09', $this->group->getKey(), $this->other->getKey()], [$row['title'], $row['excerpt'], $row['day'], $row['groupId'], $row['authorId']]));
        $this->assertFound('talk', [$said->getKey()], fn (array $row) => $this->assertSame($this->group->name, $row['groupName']));
        $this->assertFound('group', [$named->getKey()], fn (array $row) => $this->assertSame('We walk', $row['excerpt']));
        $this->assertFound('message', [$message->getKey()], fn (array $row) => $this->assertSame($this->other->getKey(), $row['conversationMemberId']));

        // What the member wrote is in the conversation of the one they wrote it to.
        Sanctum::actingAs($this->other, McpAbilities::granted(readOnly: true));
        $this->assertFound('message', [$theirs->getKey(), $message->getKey()], fn (array $row) => $this->assertNotSame($this->other->getKey(), $row['conversationMemberId']));
    }

    public function test_a_first_call_that_finds_nothing_names_the_kinds_that_do(): void
    {
        $this->say($this->group, $this->other, 'By the harbour');
        $message = DirectMessage::factory()->create(['sender_id' => $this->other->getKey(), 'subject' => null, 'body' => 'harbour']);
        DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $this->me->getKey()]);
        $foundIn = fn (array $kinds) => $this->search('diary')->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json->where('foundIn', $kinds)->etc());

        $foundIn(['talk', 'message']);
        // One that does not reach the messages is not told of them.
        Sanctum::actingAs($this->me, array_values(array_diff(McpAbilities::granted(readOnly: true), [McpAbilities::MESSAGES])));
        $foundIn(['talk']);
    }

    public function test_an_answer_with_nothing_in_it_says_what_to_do_next(): void
    {
        $this->say($this->group, $this->other, 'By the harbour');
        $next = fn (?string $words, string $kind, string $keyword) => $this->search($kind, $keyword)->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json->where('tryNext', $words)->etc());

        $next('Do not answer yet. Call search again with kind=talk.', 'diary', 'harbour');
        $next('Nothing was found that has all of these words. Try one of them alone, or another word.', 'talk', 'ferry lighthouse');
        $next('Do not answer yet. Nothing was found that has all of these words. Call search again with one of them: keyword=harbour with kind=talk.', 'diary', 'Harbour lighthouse harbour');
        $this->say($this->group, $this->other, 'The lamp is out');
        Diary::factory()->create(['member_id' => $this->other->getKey(), 'visibility' => Visibility::Members, 'body' => 'harbour']);
        $next('Do not answer yet. Nothing was found that has all of these words. Call search again with one of them: keyword=lamp with kind=talk; keyword=harbour with kind=diary or talk.', 'diary', 'harbour lamp');
        $next('Try a shorter or another word. Comments, replies, polls and the talk of groups you have not joined are not searched.', 'talk', 'lighthouse');
        $next(null, 'talk', 'harbour');
        // A kind this connection does not reach is not named for one word either.
        $message = DirectMessage::factory()->create(['sender_id' => $this->other->getKey(), 'subject' => null, 'body' => 'anchor']);
        DirectMessageRecipient::factory()->create(['direct_message_id' => $message->getKey(), 'recipient_id' => $this->me->getKey()]);
        Sanctum::actingAs($this->me, array_values(array_diff(McpAbilities::granted(readOnly: true), [McpAbilities::MESSAGES])));
        $next('Nothing was found that has all of these words. Try one of them alone, or another word.', 'diary', 'anchor ferry');
    }

    /** Told to try another word there, an AI would give up the one that finds the post. */
    public function test_an_empty_part_of_the_posts_says_to_read_on(): void
    {
        $old = Diary::factory()->create(['member_id' => $this->other->getKey(), 'body' => 'harbour', 'created_at' => now()->subYear()]);
        Diary::factory()->count(3)->create(['member_id' => $this->other->getKey(), 'body' => 'hill', 'created_at' => now()->subDay()]);
        $read = fn (?StreamCursor $before): SearchPage => app(SearchEntries::class)($this->me, SearchKind::Diary, ['harbour'], $before, window: 2);
        $next = fn (SearchPage $page, array $foundIn, bool $first): ?string => McpSearchSerializer::results(SearchKind::Diary, $page, $this->me, ['harbour'], $foundIn, $first)['tryNext'];

        $page = $read(null);
        $this->assertSame('Older posts have not been looked at yet: search again with the same words and this cursor.', $next($page, [], true));
        $this->assertSame('Older posts have not been looked at yet: search again with the same words and this cursor. Or with kind=talk, which has them.', $next($page, [SearchKind::Talk], true));
        $this->assertStringStartsWith('Older posts', (string) $next($page, [], false));

        $found = $read($page->next);
        $this->assertSame([$old->getKey()], $found->rows->modelKeys());
        $this->assertNull($next($found, [], false));
    }

    public function test_an_author_who_blocks_the_member_is_not_found(): void
    {
        Diary::factory()->create(['member_id' => $this->other->getKey(), 'visibility' => Visibility::Members, 'body' => 'harbour']);
        DB::table('member_blocks')->insert(['blocker_id' => $this->other->getKey(), 'blocked_id' => $this->me->getKey(), 'created_at' => now()]);

        $this->assertFound('diary', []);
    }

    public function test_pages_follow_each_other_by_a_cursor_that_says_nothing(): void
    {
        $posts = TimelinePost::factory()->count(25)->create(['member_id' => $this->other->getKey(), 'visibility' => Visibility::Members, 'body' => 'harbour']);
        $first = null;
        $this->search('timeline')->assertOk()->assertStructuredContent(function (AssertableJson $json) use (&$first): void {
            $first = $json->toArray();
            $json->etc();
        });

        $this->assertCount(20, $first['results']);
        $this->assertTrue($first['hasMore']);
        $this->assertStringNotContainsString('|', $first['cursor']);
        $this->search('timeline', more: ['cursor' => $first['cursor']])->assertOk()->assertStructuredContent(fn (AssertableJson $json) => $json
            ->has('results', 5)->where('hasMore', false)->where('cursor', null)->where('results.4.id', $posts->first()->getKey())->etc());

        foreach (['nonsense', '2026-01-01T00:00:00+09:00|1'] as $cursor) {
            $this->search('timeline', more: ['cursor' => $cursor])->assertHasErrors(['That cursor does not read']);
        }
    }

    public function test_the_kinds_on_offer_are_the_units_that_are_on(): void
    {
        $this->setSnsSetting(Feature::Timeline->settingKey(), false);

        $this->assertNotContains('timeline', app(SearchTool::class)->toArray()['inputSchema']['properties']['kind']['enum']);
        $this->search('timeline')->assertHasErrors();
        $this->search('diary')->assertOk();
    }

    public function test_a_token_kept_from_the_messages_does_not_search_them(): void
    {
        Sanctum::actingAs($this->me, McpAbilities::granted(readOnly: true, messages: false));

        $this->assertNotContains('message', app(SearchTool::class)->toArray()['inputSchema']['properties']['kind']['enum']);
        $this->search('message')->assertHasErrors();
        $this->search('talk')->assertOk();

        foreach ([Feature::Diary, Feature::Timeline, Feature::Group] as $feature) {
            $this->setSnsSetting($feature->settingKey(), false);
        }
        $this->assertFalse(app(SearchTool::class)->shouldRegister(), 'Nothing is left to search.');
    }

    public function test_a_keyword_the_screen_refuses_is_refused(): void
    {
        foreach (['', " \u{3000} ", str_repeat('x', 101), 'a b c d e f g h i j k', ['x']] as $keyword) {
            $this->search('diary', $keyword)->assertHasErrors();
        }
    }

    public function test_searches_are_counted_per_member(): void
    {
        config(['openpne.throttle.search' => 1]);

        $this->search('diary')->assertOk();
        $this->search('diary')->assertHasErrors(['Too many searches.']);
    }

    public function test_a_page_costs_the_same_however_many_rows_it_has(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->search('topic')->assertOk();

            return count(DB::getQueryLog());
        };
        $topic = fn () => GroupTopic::factory()->create(['group_id' => $this->group()->getKey(), 'member_id' => Member::factory()->create()->getKey(), 'body' => 'harbour']);
        $topic();
        $count();
        $one = $count();
        $topic();
        $topic();

        $this->assertSame($one, $count());
    }
}
