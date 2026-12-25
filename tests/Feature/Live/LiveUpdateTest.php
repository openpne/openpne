<?php

declare(strict_types=1);

namespace Tests\Feature\Live;

use App\Features\DirectMessage\Actions\SendDirectMessage;
use App\Features\DirectMessage\DirectMessageComposeData;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Reactions\ReactionVocabulary;
use App\Live\LiveHub;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LiveUpdateTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        config(['openpne.surface_mode' => 'modern_default', 'openpne.live.url' => 'http://127.0.0.1:7070', 'openpne.live.secret' => self::SECRET]);
        Http::preventStrayRequests();
        Http::fake(['127.0.0.1:7070/*' => Http::response()]);
    }

    /** @return array{Group, Member, Member} */
    private function room(TopicReadAccess $read = TopicReadAccess::Everyone): array
    {
        $group = Group::factory()->create(['topic_read_access' => $read]);
        $members = Member::factory()->count(2)->create();
        foreach ($members as $member) {
            GroupMember::factory()->create(['group_id' => $group->getKey(), 'member_id' => $member->getKey()]);
        }

        return [$group, ...$members];
    }

    /** @return list<string> the topics told so far, in order */
    private function told(): array
    {
        return Http::recorded()->map(fn (array $pair): string => $pair[0]->data()['topic'])->all();
    }

    private function claims(string $token): object
    {
        return JWT::decode($token, new Key(self::SECRET, 'HS256'));
    }

    public function test_a_message_a_reaction_and_an_edit_each_tell_the_room(): void
    {
        [$group, $author] = $this->room();
        $talk = "/groups/{$group->getKey()}/talk";

        $id = $this->actingAs($author)->postJson($talk, ['body' => 'hello'])->assertCreated()->json('id');
        $this->assertSame([LiveHub::room($group->getKey())], $this->told());

        $this->postJson("{$talk}/messages/{$id}/reactions", ['emoji' => ReactionVocabulary::all()[0]])->assertSuccessful();
        $this->assertCount(2, $this->told());

        $this->postJson("{$talk}/messages/{$id}/edit", ['body' => 'hello again'])->assertSuccessful();
        $this->assertSame(array_fill(0, 3, LiveHub::room($group->getKey())), $this->told());
    }

    public function test_the_hub_is_told_the_name_alone_with_a_token_of_this_site_and_after_the_answer(): void
    {
        [$group, $author] = $this->room();
        $whenAnswering = null;
        Event::listen(RequestHandled::class, function () use (&$whenAnswering): void {
            $whenAnswering ??= count(Http::recorded());
        });

        $this->actingAs($author)->postJson("/groups/{$group->getKey()}/talk", ['body' => 'a secret word'])->assertCreated();

        $this->assertSame(0, $whenAnswering);
        Http::assertSent(function (Request $request) use ($group): bool {
            $topic = LiveHub::room($group->getKey());
            $this->assertSame('http://127.0.0.1:7070/.well-known/mercure', $request->url());
            $this->assertSame(['topic' => $topic, 'data' => $topic, 'private' => 'on'], $request->data());
            $claims = $this->claims(substr($request->header('Authorization')[0], 7));
            $this->assertSame(config('app.url'), $claims->iss);
            $this->assertSame(['publish'], $claims->authorization_details[0]->actions);

            return true;
        });
    }

    public function test_a_direct_message_tells_the_conversation_of_the_two_whether_written_or_sent_from_a_draft(): void
    {
        [$sender, $recipient] = Member::factory()->count(2)->create();
        $topic = LiveHub::conversation($recipient->getKey(), $sender->getKey());

        $this->actingAs($sender)->postJson("/messages/{$recipient->getKey()}", ['body' => 'hi'])->assertCreated();
        $this->assertSame([$topic], $this->told());

        $draft = app(SendDirectMessage::class)($sender, new DirectMessageComposeData((int) $recipient->getKey(), 'subject', 'later', null, null), asDraft: true);
        $this->get('/');
        $this->assertCount(1, $this->told());

        $this->post("/message/edit/{$draft->getKey()}", ['subject' => 'subject', 'body' => 'now', 'action' => 'send'])->assertRedirect();
        $this->assertSame([$topic, $topic], $this->told());
    }

    public function test_a_change_rolled_back_is_not_told(): void
    {
        DB::beginTransaction();
        LiveHub::changed('room/1');
        DB::rollBack();
        $this->get('/login');

        $this->assertSame([], $this->told());
    }

    public function test_a_hub_that_is_down_or_refuses_does_not_fail_the_post(): void
    {
        [$group, $author] = $this->room();
        Http::swap(new Factory);
        Http::fakeSequence()->pushFailedConnection()->pushFailedConnection()->push('', 401);
        Log::shouldReceive('warning')->once()->with('The live hub does not answer. Said once an hour.', ['url' => 'http://127.0.0.1:7070']);
        Log::shouldReceive('warning')->once()->with('The live hub refused a change.', ['status' => 401]);

        $this->actingAs($author)->postJson("/groups/{$group->getKey()}/talk", ['body' => 'one'])->assertCreated();
        $this->postJson("/groups/{$group->getKey()}/talk", ['body' => 'two'])->assertCreated();
        $this->postJson("/groups/{$group->getKey()}/talk", ['body' => 'three'])->assertCreated();
    }

    public function test_the_talk_page_and_a_poll_that_asks_carry_a_ticket_for_this_room_alone(): void
    {
        [$group, , $reader] = $this->room();
        $path = "/groups/{$group->getKey()}/talk";
        $topic = LiveHub::room($group->getKey());
        $ticket = null;

        $this->actingAs($reader)->get($path)->assertInertia(function (Assert $page) use (&$ticket): void {
            $ticket = $page->toArray()['props']['live'];
        });
        $this->assertSame($topic, $ticket['topic']);
        $claims = $this->claims($ticket['token']);
        $this->assertSame((string) $reader->getKey(), $claims->sub);
        $this->assertSame(['subscribe'], $claims->authorization_details[0]->actions);
        $this->assertSame([$topic], array_column($claims->authorization_details[0]->topics, 'match'));
        $this->assertSame($ticket['seconds'], $claims->exp - $claims->iat);

        $this->getJson("{$path}/messages")->assertJsonMissingPath('live');
        $this->getJson("{$path}/messages?live=1")->assertJsonPath('live.topic', $topic);
    }

    public function test_whoever_may_not_read_the_room_gets_no_ticket(): void
    {
        [$group] = $this->room(TopicReadAccess::MembersOnly);

        $this->actingAs(Member::factory()->create())->getJson("/groups/{$group->getKey()}/talk/messages?live=1")->assertNotFound()->assertJsonMissingPath('live');
    }

    public function test_a_conversation_carries_a_ticket_for_the_two_and_the_withdrawn_carry_none(): void
    {
        [$viewer, $counterpart] = Member::factory()->count(2)->create();
        $topic = LiveHub::conversation($viewer->getKey(), $counterpart->getKey());

        $this->actingAs($viewer)->get("/messages/{$counterpart->getKey()}")->assertInertia(fn (Assert $page) => $page->where('live.topic', $topic)->etc());
        $this->getJson("/messages/{$counterpart->getKey()}/messages?live=1")->assertJsonPath('live.topic', $topic);
        $this->get('/messages/withdrawn')->assertInertia(fn (Assert $page) => $page->where('live', null)->etc());
        $this->getJson('/messages/withdrawn/messages?live=1')->assertOk()->assertJsonPath('live', null);
    }

    public function test_a_site_without_a_hub_or_with_a_short_secret_tells_nobody_and_gives_no_ticket(): void
    {
        [$group, $author] = $this->room();

        foreach ([['openpne.live.url' => ''], ['openpne.live.url' => 'http://127.0.0.1:7070', 'openpne.live.secret' => 'short']] as $settings) {
            config($settings);
            $this->actingAs($author)->postJson("/groups/{$group->getKey()}/talk", ['body' => 'hello'])->assertCreated();
            $this->get("/groups/{$group->getKey()}/talk")->assertInertia(fn (Assert $page) => $page->where('live', null)->etc());
        }
        $this->assertSame([], $this->told());
    }
}
