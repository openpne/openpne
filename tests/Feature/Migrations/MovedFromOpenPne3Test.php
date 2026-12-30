<?php

declare(strict_types=1);

namespace Tests\Feature\Migrations;

use App\Models\Diary;
use App\Models\File;
use App\Models\Member;
use App\Models\UpgradeState;
use App\Support\Visibility;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A site that came from OpenPNE 3 through 2027.01.01 (docs/upgrading-from-openpne3.md) takes this version's migrations
 * and still opens for its members. The upgrade itself is no longer here, so the site is a dump of that release's work.
 */
class MovedFromOpenPne3Test extends TestCase
{
    private string $database;

    protected function setUp(): void
    {
        // The dump names MySQL's collations, and 2027.01.01 reads OpenPNE 3 on MySQL only.
        $this->skipBeforeBootUnlessOn(['mysql'], 'A site is moved from OpenPNE 3 on MySQL only.');

        parent::setUp();

        $this->database = DB::connection()->getDatabaseName().'_moved';
        config(['database.connections.moved_server' => [...DB::connection()->getConfig(), 'name' => 'moved_server', 'url' => null, 'database' => null]]);
        DB::connection('moved_server')->statement("DROP DATABASE IF EXISTS `{$this->database}`");
        DB::connection('moved_server')->statement("CREATE DATABASE `{$this->database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin");
        config(['database.connections.moved' => [...DB::connection()->getConfig(), 'name' => 'moved', 'url' => null, 'database' => $this->database], 'database.default' => 'moved']);

        $dump = (string) gzdecode((string) file_get_contents(base_path('tests/Fixtures/moved-from-openpne3/site.sql.gz')));
        // mysqldump escapes a line break inside a value, so a statement ends where a line does.
        foreach (explode(";\n", $dump) as $statement) {
            if (trim($statement) !== '') {
                DB::unprepared($statement);
            }
        }
        // The dump switched the session's checks and mode; the migrations meet a site's own.
        DB::purge('moved');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            DB::purge('moved');
            DB::connection('moved_server')->statement("DROP DATABASE IF EXISTS `{$this->database}`");
            DB::purge('moved_server');
        }

        parent::tearDown();
    }

    public function test_it_updates_and_opens_for_its_members(): void
    {
        $before = $this->brought();

        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        $this->assertSame($before, $this->brought());
        $this->assertTrue(Schema::hasTable('diary'), 'OpenPNE 3\'s own tables stay until the operator drops them.');
        $this->assertFalse(UpgradeState::unfinished());

        $this->post('/login', ['email' => 'm2@example.test', 'password' => 'wrong'])->assertSessionHasErrors();
        $this->assertGuest();
        $this->post('/login', ['email' => 'm2@example.test', 'password' => 'pass2'])->assertRedirect('/');
        $this->assertAuthenticatedAs(Member::query()->findOrFail(2));

        $this->get('/diary/1')->assertOk()->assertSee('<span class="op_b">太</span>', false)->assertDontSee('op:b')->assertSee('こめんと');
        $this->get(File::query()->findOrFail(102)->url())->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get('/diary/2')->assertOk();
        $this->get('/diary/3')->assertNotFound();
        $this->get('/groups/1')->assertOk()->assertSee('最初の会');
        // OpenPNE 3's own addresses; one of its activities is a timeline post here, or a message of the group's talk.
        $this->get('/community/1')->assertRedirect('/groups/1');
        $this->get('/timeline/show/id/1')->assertRedirect('/timeline/1');
        $this->get('/timeline/show/id/4')->assertRedirect('/groups/1/talk?m=4');
        $this->get('/timeline/1')->assertOk()->assertSee('ひとことへの返事');
        // Classic, with OpenPNE 3's words.
        $this->get('/', ['Accept-Language' => 'ja'])->assertOk()->assertSee('id="LayoutA"', false)->assertSee('コミュニティ')->assertDontSee('グループ');
        $this->get('/message/receiveList')->assertOk()->assertSee('Re:件名');

        $this->flushSession();
        $this->freshRequestState();
        $this->post('/login', ['email' => 'm4@example.test', 'password' => 'pass4'])->assertRedirect('/');
        $this->get('/diary/1')->assertOk();
        $this->get('/diary/2')->assertNotFound();
        $this->assertSame(Visibility::Private, Diary::query()->findOrFail(3)->visibility);

        $this->artisan('openpne:prune-ownerless-files', ['--dry-run' => true])->assertSuccessful();
    }

    /** @return array<string, mixed> what the upgrade brought, which no update may lose (docs/internals/upgrade.md, "What must stay") */
    private function brought(): array
    {
        $brought = [];
        foreach (['diaries', 'diary_comments', 'direct_messages', 'group_events', 'group_messages', 'group_topic_comments', 'group_topics', 'timeline_posts'] as $table) {
            $brought[$table] = DB::table($table)->orderBy('id')->pluck('created_at', 'id')->all();
            $this->assertNotEmpty($brought[$table], $table);
        }
        $brought['read'] = DB::table('direct_message_recipients')->orderBy('id')->pluck('read_at', 'id')->all();
        foreach (['banners', 'files', 'file_bin', 'friendships', 'gadgets', 'group_members', 'groups', 'member_blocks', 'member_profiles', 'members', 'navigations', 'openpne4_upgrade_state', 'term_overrides'] as $table) {
            $brought[$table] = DB::table($table)->count();
            $this->assertGreaterThan(0, $brought[$table], $table);
        }

        return $brought;
    }
}
