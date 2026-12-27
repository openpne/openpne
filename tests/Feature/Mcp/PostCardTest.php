<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Mcp\Card\CardNote;
use App\Mcp\Card\PostCard;
use App\Mcp\McpAbilities;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\Poll;
use App\Support\Feature;
use Illuminate\Testing\TestResponse;

class PostCardTest extends McpTestCase
{
    private const DRAWN = ['read-poll', 'list-polls', 'read-event', 'list-events', 'list-calendar-entries'];

    private const EVERY = [McpAbilities::READ, McpAbilities::WRITE, McpAbilities::MEMBER, McpAbilities::MESSAGES];

    private Group $group;

    private Member $reader;

    private Poll $poll;

    private GroupEvent $event;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([Feature::Polls, Feature::GroupEvent, Feature::GroupCalendar] as $feature) {
            $this->setSnsSetting($feature->settingKey(), true);
        }
        $this->group = $this->group(TopicReadAccess::Everyone);
        $this->reader = $this->memberOf($this->group);
        CreatePoll::in($this->say($this->group, $this->reader, 'Which day?'), new PollDraft('Which day?', ['Sat', 'Sun']));
        $this->poll = Poll::query()->sole();
        $this->event = GroupEvent::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $this->reader->getKey(), 'open_date' => now()->addDays(3)->toDateString()]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<string>  $abilities
     */
    private function rpc(string $method, array $params = [], ?Member $as = null, array $abilities = self::EVERY): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->token($as ?? $this->reader, $abilities))
            ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params])->assertOk();
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $abilities
     * @return array<string, mixed>
     */
    private function note(string $tool, array $arguments = [], ?Member $as = null, array $abilities = self::EVERY): array
    {
        return $this->rpc('tools/call', ['name' => $tool, 'arguments' => (object) $arguments], $as, $abilities)->json('result._meta')[CardNote::KEY];
    }

    public function test_the_tools_that_are_drawn_name_the_page_and_a_client_can_read_it(): void
    {
        $tools = collect($this->rpc('tools/list')->json('result.tools'))->filter(fn (array $tool): bool => isset($tool['_meta']['ui']));
        $this->assertEqualsCanonicalizing(self::DRAWN, $tools->pluck('name')->all());
        $this->assertSame(['ui://openpne/post-card'], $tools->pluck('_meta.ui.resourceUri')->unique()->values()->all());

        $page = $this->rpc('resources/read', ['uri' => 'ui://openpne/post-card'])->json('result.contents.0');
        $this->assertSame('text/html;profile=mcp-app', $page['mimeType']);
        $this->assertStringContainsString('参加をキャンセル', $page['text']);
        $this->assertStringContainsString('Cancel participation', $page['text']);
        // Nothing may be loaded, so nothing is asked for.
        $this->assertArrayNotHasKey('csp', $page['_meta']['ui'] ?? []);
        $this->assertDoesNotMatchRegularExpression('/(src|href)=/', $page['text']);
    }

    public function test_a_member_may_press_where_the_tools_would_let_them(): void
    {
        $this->assertSame([$this->poll->getKey()], $this->note('read-poll', ['poll_id' => $this->poll->getKey()])['votes']);
        $this->assertSame([$this->poll->getKey()], $this->note('list-polls')['votes']);
        foreach (['list-events' => [], 'list-calendar-entries' => [], 'read-event' => ['event_id' => $this->event->getKey()]] as $tool => $arguments) {
            $this->assertSame([$this->event->getKey()], $this->note($tool, $arguments)['joins'], $tool);
        }
    }

    public function test_no_button_for_a_reader_from_outside_a_read_only_connection_or_an_ai_account(): void
    {
        $ai = Member::factory()->aiAccount($this->reader)->create();
        GroupMember::factory()->create(['group_id' => $this->group->getKey(), 'member_id' => $ai->getKey()]);

        foreach ([[Member::factory()->create(), self::EVERY], [$this->reader, [McpAbilities::READ, McpAbilities::MEMBER]], [$ai, self::EVERY]] as [$who, $abilities]) {
            $this->assertSame([], $this->note('read-poll', ['poll_id' => $this->poll->getKey()], $who, $abilities)['votes']);
            $this->assertSame([], $this->note('read-event', ['event_id' => $this->event->getKey()], $who, $abilities)['joins']);
        }
    }

    public function test_a_connection_for_the_settings_alone_has_no_page(): void
    {
        $listed = $this->rpc('resources/list', [], null, [McpAbilities::SETTINGS, McpAbilities::WRITE]);

        $this->assertSame([], $listed->json('result.resources'));
    }

    /** A text left out would be drawn in English, and one no longer said would lie in every answer. */
    public function test_the_page_carries_the_texts_the_script_says(): void
    {
        $script = file_get_contents(resource_path('js/mcp-card/main.ts'));
        preg_match_all("/\\bt\\('([^']+)'/", $script, $said);
        $phrases = file_get_contents(resource_path('js/lib/count-phrase.ts'));
        $used = $said[1];
        foreach (['headcountPhrase', 'takingPartPhrase', 'morePhrase'] as $helper) {
            $this->assertSame(1, preg_match('/export function '.$helper.'\\(.*?\\n}/s', $phrases, $body));
            preg_match_all("/\\bt\\('([^']+)'/", $body[0], $more);
            $used = [...$used, ...$more[1]];
        }

        $this->assertEqualsCanonicalizing(array_values(array_unique($used)), PostCard::TEXTS);
    }
}
