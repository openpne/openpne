<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Features\Group\Actions\DeleteGroup;
use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTalk\Actions\DeleteGroupMessage;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\GroupMessageImage;
use App\Models\ImportedAuthor;
use App\Models\Member;
use App\Models\TalkImport;
use App\Outbound\SafeHttpFetcher;
use App\Support\SnsSettingKey;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\FakesOutboundTransport;
use Tests\TestCase;

/** docs/internals/talk-import.md */
class TalkImportsTest extends TestCase
{
    use FakesOutboundTransport;
    use RefreshDatabase;

    private Member $administrator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAsAdmin();
        config(['openpne.surface_mode' => 'modern_default']);
        $this->administrator = auth()->user();
    }

    public function test_a_conversation_becomes_a_closed_group_with_everything_at_its_own_time(): void
    {
        Notification::fake();
        $import = $this->open();
        $this->assertSame(3, $this->send($import, [
            $this->said('1', '花子', '2024-04-04T09:05:00', 'おはよう'),
            $this->said('2', '太郎', '2024-04-04T09:05:00', 'はい', replyTo: '1'),
            $this->said('3', '花子', '2024-04-04T00:06:00Z', "では\r\n後で"),
        ])->json('added'));

        $group = $import->group;
        $this->assertSame([JoinPolicy::Approval, TopicReadAccess::MembersOnly], [$group->register_policy, $group->topic_read_access]);
        $this->assertSame([[$this->administrator->id, GroupRole::Admin]], $group->members->map(fn ($row) => [$row->member_id, $row->role])->all());
        $said = GroupMessage::query()->where('group_id', $group->id)->orderBy('id')->get();
        $this->assertSame([null, $said[0]->id, null], $said->pluck('in_reply_to_id')->all());
        $this->assertSame("では\n後で", $said[2]->body);
        $this->assertSame(['2024-04-04T09:05:00', '2024-04-04T09:06:00'], [$said[0]->created_at->setTimezone('Asia/Tokyo')->format('Y-m-d\TH:i:s'), $said[2]->created_at->setTimezone('Asia/Tokyo')->format('Y-m-d\TH:i:s')]);
        $this->assertSame([null, null, null], $said->pluck('member_id')->all());
        Notification::assertNothingSent();

        $this->get("/groups/{$group->id}/talk")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('page.messages', fn ($messages) => collect($messages)->pluck('author.name')->sort()->values()->all() === ['太郎', '花子', '花子']
                && collect($messages)->every(fn ($message) => $message['author']['id'] < 0)));
        $this->assertSame(['talk.imported'], DB::table('admin_operations')->pluck('operation')->all());
        $this->actingAs(Member::factory()->create())->get("/groups/{$group->id}/talk")->assertNotFound();
    }

    public function test_run_again_it_adds_only_what_is_new_and_brings_back_nothing_deleted_here(): void
    {
        $import = $this->open();
        $first = [$this->said('1', '花子', '2024-04-04T09:05:00', 'a'), $this->said('2', '花子', '2024-04-04T09:06:00', 'b')];
        $this->send($import, $first);
        app(DeleteGroupMessage::class)($this->administrator, GroupMessage::query()->where('body', 'a')->sole());

        $this->assertSame(1, $this->send($import, [...$first, $this->said('3', '花子', '2024-04-04T09:07:00', 'c', replyTo: '1'), $this->said('3', '花子', '2024-04-04T09:07:00', 'c')])->json('added'));
        $this->assertSame(['b', 'c'], GroupMessage::query()->orderBy('id')->pluck('body')->all());
        $this->assertSame([], $this->postJson("/admin/talk-imports/{$import->id}/missing", ['messages' => [['key' => '1', 'count' => 2]]])->json('0'));
        $this->file($import, $first[0], 1)->assertOk()->assertExactJson(['added' => false]);
        $this->assertSame(0, GroupMessageImage::count());

        $this->assertSame([['imports' => [['id' => $import->id, 'name' => '花見の会']], 'taken' => true], ['imports' => [], 'taken' => false]], $this->postJson('/admin/talk-imports/known', ['conversations' => [
            ['source' => 'line', 'key' => '花見の会', 'name' => '花見の会'],
            ['source' => 'slack', 'key' => '花見の会', 'name' => 'general'],
        ]])->json());
    }

    public function test_files_take_their_places_and_the_first_writes_a_message_without_words(): void
    {
        $import = $this->open();
        $message = $this->said('1', '花子', '2024-04-04T09:05:00', '');
        $this->assertSame([1, 2], $this->postJson("/admin/talk-imports/{$import->id}/missing", ['messages' => [['key' => '1', 'count' => 2]]])->json('0'));

        $this->file($import, $message, 2)->assertExactJson(['added' => true]);
        $this->file($import, $message, 2)->assertExactJson(['added' => false]);
        $this->file($import, $message, 1, UploadedFile::fake()->createWithContent('a.txt', 'words'))->assertExactJson(['added' => true]);
        $this->assertSame([1, 2], GroupMessage::query()->sole()->images->pluck('number')->all());

        // A picture that is refused leaves no empty message behind.
        $this->file($import, $this->said('2', '花子', '2024-04-04T09:06:00', ''), 1, UploadedFile::fake()->create('big.pdf', 20000, 'application/pdf'))->assertUnprocessable();
        $this->assertSame(1, GroupMessage::count());
    }

    public function test_a_linked_file_is_fetched_from_the_service_alone(): void
    {
        $this->resolvesTo('files.slack.com', ['93.184.216.34']);
        $this->queueBinary('plain words', 'text/plain');
        $this->app->instance(SafeHttpFetcher::class, $this->fakeFetcher());
        $import = $this->open('slack', 'C1');
        $message = $this->said('1', '花子', '2024-04-04T09:05:00Z', '');
        $link = fn (string $url) => $this->postJson("/admin/talk-imports/{$import->id}/files", ['message' => json_encode($message), 'number' => 1, 'url' => $url, 'name' => 'メモ.txt']);

        foreach (['http://files.slack.com/a', 'https://files.slack.com.example.com/a', 'https://files.slack.com@127.0.0.1/a', 'https://files.slack.com:8443/a', 'https://127.0.0.1/a', 'file:///etc/passwd', 'https://cdn.discordapp.com/a'] as $url) {
            $link($url)->assertUnprocessable();
        }
        $this->assertSame([], $this->outboundRequests);

        $link('https://files.slack.com/files-pri/T1-F1/download/memo.txt?t=xoxe-1')->assertExactJson(['added' => true]);
        $file = GroupMessageImage::query()->sole()->file;
        $this->assertSame('メモ.txt', $file->original_filename ?? $file->name);

        // What a spent token leads to.
        $this->queueResponse(new Response(200, ['Content-Type' => 'text/html'], '<html>Sign in</html>'));
        $this->postJson("/admin/talk-imports/{$import->id}/files", ['message' => json_encode($message), 'number' => 2, 'url' => 'https://files.slack.com/b.png', 'name' => 'b.png'])->assertUnprocessable();
    }

    public function test_an_author_is_matched_to_a_member_who_joins_and_can_be_taken_back(): void
    {
        $import = $this->open();
        $this->send($import, [$this->said('1', '花子', '2024-04-04T09:05:00', 'a'), $this->said('2', '太郎', '2024-04-04T09:06:00', 'b')]);
        $hanako = Member::factory()->create(['name' => '花子']);
        $author = ImportedAuthor::query()->where('name', '花子')->sole();

        $this->get("/admin/talk-imports?import={$import->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->has('chosen.authors', 2)
            ->where('chosen.authors', fn ($authors) => collect($authors)->firstWhere('name', '花子')['suggested']['id'] === $hanako->id));
        $this->postJson('/admin/talk-imports/people', ['name' => '花'])->assertJsonPath('*.id', [$hanako->id]);

        $this->post("/admin/talk-imports/authors/{$author->id}", ['member' => $hanako->id])->assertSessionHasNoErrors();
        $this->assertSame($hanako->id, GroupMessage::query()->where('body', 'a')->sole()->member_id);
        $this->assertNull(GroupMessage::query()->where('body', 'b')->sole()->member_id);
        $this->assertTrue($import->group->members()->where('member_id', $hanako->id)->exists());
        // A later export goes to the member too.
        $this->send($import, [$this->said('3', '花子', '2024-04-04T09:07:00', 'c')]);
        $this->assertSame($hanako->id, GroupMessage::query()->where('body', 'c')->sole()->member_id);

        $this->post("/admin/talk-imports/authors/{$author->id}", ['member' => null])->assertSessionHasNoErrors();
        $this->assertSame('花子', GroupMessage::query()->where('body', 'a')->sole()->speakerName());
        $this->assertSame(['talk.imported', 'talk.imported_author_linked', 'talk.imported_author_unlinked'], DB::table('admin_operations')->orderBy('id')->pluck('operation')->all());
    }

    public function test_a_matched_member_who_withdraws_does_not_leave_the_old_name(): void
    {
        $import = $this->open();
        $this->send($import, [$this->said('1', '花子', '2024-04-04T09:05:00', 'a')]);
        $hanako = Member::factory()->create();
        $author = ImportedAuthor::query()->sole();
        $this->post("/admin/talk-imports/authors/{$author->id}", ['member' => $hanako->id]);
        $hanako->delete();

        $this->assertNull(GroupMessage::query()->sole()->speakerName());
        $this->get("/admin/talk-imports?import={$import->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('chosen.authors.0.withdrawn', true));
    }

    public function test_deleting_the_group_takes_the_names_with_it(): void
    {
        [$gone, $kept] = [$this->open(), $this->open('line', '町内会', '町内会')];
        $this->send($gone, [$this->said('1', '花子', '2024-04-04T09:05:00', 'a'), $this->said('2', '太郎', '2024-04-04T09:05:00', 'a')]);
        $this->send($kept, [$this->said('1', '太郎', '2024-04-04T09:05:00', 'a')]);

        app(DeleteGroup::class)($this->administrator, $gone->group);
        $this->assertSame(['太郎'], ImportedAuthor::query()->pluck('name')->all());
        $this->assertSame([$kept->id], TalkImport::query()->pluck('id')->all());
        $this->assertSame(1, DB::table('imported_messages')->count());
    }

    public function test_what_was_misread_is_refused_whole(): void
    {
        $import = $this->open();
        $good = $this->said('1', '花子', '2024-04-04T09:05:00', 'a');
        foreach ([['at' => '1970-01-01T00:00:00'], ['at' => 'yesterday-ish'], ['at' => '2999-01-01T00:00:00'], ['author' => ['key' => 'a']], ['body' => str_repeat('あ', 16001)], ['key' => ['x']]] as $bad) {
            $this->send($import, [$good, [...$good, 'key' => '2', ...$bad]])->assertUnprocessable();
        }
        $this->assertSame(0, GroupMessage::count());
        $this->postJson('/admin/talk-imports', ['source' => 'line', 'key' => 'x', 'name' => '花見の会'])->assertJsonValidationErrors('name');
        $this->postJson('/admin/talk-imports', ['source' => 'fax', 'key' => 'x', 'name' => 'y'])->assertJsonValidationErrors('source');
        $this->assertSame(1, Group::count());
    }

    public function test_only_administrators_and_only_while_talk_is_on(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, false);
        $this->get('/admin/talk-imports')->assertNotFound();
        $this->setSnsSetting(SnsSettingKey::FeatureGroupTalkEnabled, true);
        $this->get('/admin/talk-imports')->assertOk();

        $this->actingAs(Member::factory()->create());
        $this->assertNotSame(200, $this->postJson('/admin/talk-imports', ['source' => 'line', 'key' => 'x', 'name' => 'y'])->status());
        $this->assertSame(0, TalkImport::count());
    }

    private function open(string $source = 'line', string $key = '花見の会', string $name = '花見の会'): TalkImport
    {
        return TalkImport::query()->findOrFail($this->postJson('/admin/talk-imports', ['source' => $source, 'key' => $key, 'name' => $name])->assertOk()->json('id'));
    }

    /** @return array<string, mixed> */
    private function said(string $key, string $name, string $at, string $body, ?string $replyTo = null): array
    {
        return ['key' => $key, 'at' => $at, 'author' => ['key' => $name, 'name' => $name], 'body' => $body, 'replyTo' => $replyTo];
    }

    /** @param  list<array<string, mixed>>  $messages */
    private function send(TalkImport $import, array $messages): TestResponse
    {
        return $this->postJson("/admin/talk-imports/{$import->id}/messages", ['messages' => $messages]);
    }

    /** @param  array<string, mixed>  $message */
    private function file(TalkImport $import, array $message, int $number, ?UploadedFile $file = null): TestResponse
    {
        return $this->post("/admin/talk-imports/{$import->id}/files", ['message' => json_encode($message), 'number' => $number, 'file' => $file ?? UploadedFile::fake()->image('a.png', 20, 20)], ['Accept' => 'application/json']);
    }
}
