<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Features\Group\Actions\DeleteGroup;
use App\Features\Group\BoardBumpedAt;
use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTalk\Actions\DeleteGroupMessage;
use App\Features\GroupTopic\Actions\DeleteTopic;
use App\Features\GroupTopic\TopicReadAccess;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Models\GroupMessageImage;
use App\Models\GroupTopic;
use App\Models\ImportedAuthor;
use App\Models\ImportedGroup;
use App\Models\Member;
use App\Support\SnsSettingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** docs/internals/importing.md */
class ImportsTest extends TestCase
{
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
        $this->assertSame(['group.imported'], DB::table('admin_operations')->pluck('operation')->all());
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
        $this->assertSame([], $this->postJson("/admin/imports/{$import->id}/missing", ['posts' => [['kind' => 'message', 'id' => '1', 'count' => 2]]])->json('0'));
        $this->file($import, $first[0], 1)->assertOk()->assertExactJson(['added' => false]);
        $this->assertSame(0, GroupMessageImage::count());

        $this->assertSame([['imports' => [['id' => $import->id, 'name' => '花見の会']], 'taken' => true], ['imports' => [], 'taken' => false]], $this->postJson('/admin/imports/known', ['source' => 'line ', 'groups' => [
            ['id' => '花見の会', 'name' => '花見の会'],
            ['id' => 'other', 'name' => 'general'],
        ]])->json());
    }

    public function test_files_take_their_places_and_the_first_writes_a_message_without_words(): void
    {
        $import = $this->open();
        $message = $this->said('1', '花子', '2024-04-04T09:05:00', '');
        $this->assertSame([1, 2], $this->postJson("/admin/imports/{$import->id}/missing", ['posts' => [['kind' => 'message', 'id' => '1', 'count' => 2]]])->json('0'));

        $this->file($import, $message, 2)->assertExactJson(['added' => true]);
        $this->file($import, $message, 2)->assertExactJson(['added' => false]);
        $this->file($import, $message, 1, UploadedFile::fake()->createWithContent('a.txt', 'words'))->assertExactJson(['added' => true]);
        $this->assertSame([1, 2], GroupMessage::query()->sole()->images->pluck('number')->all());

        // A picture that is refused leaves no empty message behind.
        $this->file($import, $this->said('2', '花子', '2024-04-04T09:06:00', ''), 1, UploadedFile::fake()->create('big.pdf', 20000, 'application/pdf'))->assertUnprocessable();
        $this->assertSame(1, GroupMessage::count());
    }

    public function test_topics_and_their_comments_go_to_the_board_under_the_names_they_came_with(): void
    {
        Notification::fake();
        $import = $this->open();
        $topic = $this->said('t', '花子', '2024-04-01T20:00:00', '水と帽子', kind: 'topic', more: ['title' => '持ち物']);
        $comment = fn (string $id, string $at, string $text) => $this->said($id, '太郎', $at, $text, kind: 'comment', more: ['topic' => 't']);
        $this->assertSame(3, $this->send($import, [$topic, $comment('1', '2024-04-01T21:00:00', 'はい'), $comment('2', '2024-04-02T21:00:00', '了解')])->json('added'));
        $this->file($import, $topic, 5)->assertExactJson(['added' => true]);
        $this->file($import, $comment('3', '2024-04-03T21:00:00', ''), 1)->assertExactJson(['added' => true]);
        // The same id as a message is another post.
        $this->assertSame(1, $this->send($import, [$this->said('t', '花子', '2024-04-01T20:00:00', 'a')])->json('added'));

        $made = GroupTopic::query()->sole();
        $this->assertSame(['持ち物', '花子', null], [$made->name, $made->speakerName(), $made->member_id]);
        $this->assertSame([1, 2, 3], $made->comments()->orderBy('id')->pluck('number')->all());
        $this->assertSame(['2024-04-01 20:00', '2024-04-03 21:00'], [$made->created_at->setTimezone('Asia/Tokyo')->format('Y-m-d H:i'), $made->bumped_at->setTimezone('Asia/Tokyo')->format('Y-m-d H:i')]);
        $this->assertSame(0, BoardBumpedAt::drift(GroupTopic::class));
        Notification::assertNothingSent();

        $this->get("/topics/{$made->id}")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('topic.author.name', '花子')->where('topic.author.id', fn ($id) => $id < 0)->where('thread.comments.0.author.name', '太郎'));
        $this->get("/groups/{$import->group_id}/topics")->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('topics.data.0.author.name', '花子'));
        $this->get('/admin/posts?kind=topics')->assertInertia(fn (AssertableInertia $page) => $page->where('list.rows.0.member', ['name' => '花子', 'url' => null]));
        config(['openpne.surface_mode' => 'classic_default']);
        $this->get("/topics/{$made->id}")->assertOk()->assertSee('花子')->assertSee('太郎');

        // Matched, both are the member's, who can edit a topic with more files than a form takes.
        $taro = Member::factory()->create();
        $hanako = Member::factory()->create();
        foreach (['太郎' => $taro, '花子' => $hanako] as $name => $member) {
            $this->post('/admin/imports/authors/'.ImportedAuthor::query()->where('name', $name)->sole()->id, ['member' => $member->id])->assertSessionHasNoErrors();
        }
        $this->assertSame([$hanako->id, $taro->id], [$made->fresh()->member_id, (int) $made->comments()->value('member_id')]);
        $this->assertTrue($import->group->members()->where('member_id', $taro->id)->exists());
        foreach ([2, 3, 4] as $number) {
            $this->file($import, $topic, $number)->assertExactJson(['added' => true]);
        }
        $this->actingAs($hanako)->post("/topics/{$made->id}/edit", ['name' => '持ち物', 'body' => '水'])->assertSessionHasNoErrors();
        $this->assertSame(['水', 4], [$made->fresh()->body, $made->images()->count()]);
        $this->post("/topics/{$made->id}/edit", ['name' => '持ち物', 'body' => '水', 'images' => [UploadedFile::fake()->image('b.png')]])->assertSessionHasErrors('images');
    }

    public function test_a_topic_deleted_here_stays_away_with_its_comments_old_and_new(): void
    {
        $import = $this->open();
        $topic = $this->said('t', '花子', '2024-04-01T20:00:00', '', kind: 'topic', more: ['title' => '持ち物']);
        $comment = fn (string $id) => $this->said($id, '太郎', '2024-04-01T21:00:00', 'はい', kind: 'comment', more: ['topic' => 't']);
        $this->send($import, [$topic, $comment('1')]);
        app(DeleteTopic::class)($this->administrator, GroupTopic::query()->sole());

        $this->assertSame(0, $this->send($import, [$topic, $comment('1'), $comment('2')])->assertOk()->json('added'));
        $this->file($import, $comment('2'), 1)->assertExactJson(['added' => false]);
        $this->assertSame([0, 0], [GroupTopic::count(), DB::table('group_topic_comments')->count()]);
    }

    public function test_an_author_is_matched_to_a_member_who_joins_and_can_be_taken_back(): void
    {
        $import = $this->open();
        $this->send($import, [$this->said('1', '花子', '2024-04-04T09:05:00', 'a'), $this->said('2', '太郎', '2024-04-04T09:06:00', 'b')]);
        $hanako = Member::factory()->create(['name' => '花子']);
        $author = ImportedAuthor::query()->where('name', '花子')->sole();

        $this->get("/admin/imports?import={$import->id}")->assertInertia(fn (AssertableInertia $page) => $page
            ->has('chosen.authors', 2)
            ->where('chosen.authors', fn ($authors) => collect($authors)->firstWhere('name', '花子')['suggested']['id'] === $hanako->id));
        $this->postJson('/admin/imports/people', ['name' => '花'])->assertJsonPath('*.id', [$hanako->id]);

        $this->post("/admin/imports/authors/{$author->id}", ['member' => $hanako->id])->assertSessionHasNoErrors();
        $this->assertSame($hanako->id, GroupMessage::query()->where('body', 'a')->sole()->member_id);
        $this->assertNull(GroupMessage::query()->where('body', 'b')->sole()->member_id);
        $this->assertTrue($import->group->members()->where('member_id', $hanako->id)->exists());
        // A later export goes to the member too.
        $this->send($import, [$this->said('3', '花子', '2024-04-04T09:07:00', 'c')]);
        $this->assertSame($hanako->id, GroupMessage::query()->where('body', 'c')->sole()->member_id);

        $this->post("/admin/imports/authors/{$author->id}", ['member' => null])->assertSessionHasNoErrors();
        $this->assertSame('花子', GroupMessage::query()->where('body', 'a')->sole()->speakerName());
        $this->assertSame(['group.imported', 'group.imported_author_linked', 'group.imported_author_unlinked'], DB::table('admin_operations')->orderBy('id')->pluck('operation')->all());
    }

    public function test_a_matched_member_who_withdraws_does_not_leave_the_old_name(): void
    {
        $import = $this->open();
        $this->send($import, [$this->said('1', '花子', '2024-04-04T09:05:00', 'a')]);
        $hanako = Member::factory()->create();
        $author = ImportedAuthor::query()->sole();
        $this->post("/admin/imports/authors/{$author->id}", ['member' => $hanako->id]);
        $hanako->delete();

        $this->assertNull(GroupMessage::query()->sole()->speakerName());
        $this->get("/admin/imports?import={$import->id}")->assertInertia(fn (AssertableInertia $page) => $page->where('chosen.authors.0.withdrawn', true));
    }

    public function test_deleting_the_group_takes_the_names_with_it(): void
    {
        [$gone, $kept] = [$this->open(), $this->open('LINE', '町内会', '町内会')];
        $this->send($gone, [$this->said('1', '花子', '2024-04-04T09:05:00', 'a'), $this->said('2', '太郎', '2024-04-04T09:05:00', 'a')]);
        $this->send($kept, [$this->said('1', '太郎', '2024-04-04T09:05:00', 'a')]);

        app(DeleteGroup::class)($this->administrator, $gone->group);
        $this->assertSame(['太郎'], ImportedAuthor::query()->pluck('name')->all());
        $this->assertSame([$kept->id], ImportedGroup::query()->pluck('id')->all());
        $this->assertSame(1, DB::table('imported_posts')->count());
    }

    public function test_what_was_misread_is_refused_whole(): void
    {
        $import = $this->open();
        $good = $this->said('1', '花子', '2024-04-04T09:05:00', 'a');
        foreach ([['at' => '1970-01-01T00:00:00'], ['at' => 'yesterday-ish'], ['at' => '2999-01-01T00:00:00'], ['person' => ['id' => 'a']], ['text' => str_repeat('あ', 16001)], ['id' => ['x']], ['kind' => 'diary'], ['kind' => 'topic'], ['kind' => 'comment'], ['kind' => 'comment', 'topic' => 'nowhere']] as $bad) {
            $this->send($import, [$good, [...$good, 'id' => '2', ...$bad]])->assertUnprocessable();
        }
        $this->assertSame(0, GroupMessage::count());
        $this->postJson('/admin/imports', ['source' => 'LINE', 'id' => 'x', 'name' => '花見の会'])->assertJsonValidationErrors('name');
        $this->postJson('/admin/imports', ['source' => str_repeat('x', 65), 'id' => 'x', 'name' => 'y'])->assertJsonValidationErrors('source');
        $this->assertSame(1, Group::count());
    }

    public function test_only_administrators_and_only_while_groups_are_on(): void
    {
        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, false);
        $this->get('/admin/imports')->assertNotFound();
        $this->setSnsSetting(SnsSettingKey::FeatureGroupEnabled, true);
        $this->get('/admin/imports')->assertOk();

        $this->actingAs(Member::factory()->create());
        $this->assertNotSame(200, $this->postJson('/admin/imports', ['source' => 'LINE', 'id' => 'x', 'name' => 'y'])->status());
        $this->assertSame(0, ImportedGroup::count());
    }

    private function open(string $source = 'LINE', string $id = '花見の会', string $name = '花見の会'): ImportedGroup
    {
        return ImportedGroup::query()->findOrFail($this->postJson('/admin/imports', ['source' => $source, 'id' => $id, 'name' => $name])->assertOk()->json('id'));
    }

    /** @return array<string, mixed> */
    private function said(string $id, string $name, string $at, string $text, ?string $replyTo = null, string $kind = 'message', array $more = []): array
    {
        return ['kind' => $kind, 'id' => $id, 'at' => $at, 'person' => ['id' => $name, 'name' => $name], 'text' => $text, 'replyTo' => $replyTo, ...$more];
    }

    /** @param  list<array<string, mixed>>  $posts */
    private function send(ImportedGroup $import, array $posts): TestResponse
    {
        return $this->postJson("/admin/imports/{$import->id}/posts", ['posts' => $posts]);
    }

    /** @param  array<string, mixed>  $post */
    private function file(ImportedGroup $import, array $post, int $number, ?UploadedFile $file = null): TestResponse
    {
        return $this->post("/admin/imports/{$import->id}/files", ['post' => json_encode($post), 'number' => $number, 'file' => $file ?? UploadedFile::fake()->image('a.png', 20, 20)], ['Accept' => 'application/json']);
    }
}
