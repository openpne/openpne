<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Console\Commands\PruneOwnerlessFilesCommand;
use App\LinkCard\LinkCardImage;
use App\Models\BannerImage;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\DirectMessage;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\Member;
use App\Models\MemberImage;
use App\Models\SiteReaction;
use App\Models\Sticker;
use App\Models\TimelinePost;
use App\Models\UpgradeState;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\ResumeVerdict;
use App\Upgrade\Runner\UpgradeRunner;
use App\Upgrade\Runner\UpgradeStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PruneOwnerlessFilesCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_ownerless_file_goes_with_its_bytes(): void
    {
        $file = File::factory()->create(['byte_size' => 1234]);
        DB::table('file_bin')->insert(['file_id' => $file->id, 'bin' => 'x', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('openpne:prune-ownerless-files')
            ->expectsOutputToContain('Pruned 1 ownerless file(s), 1234 bytes.')
            ->assertSuccessful();

        $this->assertDatabaseMissing('files', ['id' => $file->id]);
        $this->assertDatabaseMissing('file_bin', ['file_id' => $file->id]);
    }

    public function test_an_owned_file_a_public_asset_and_an_openpne3_admin_image_are_kept(): void
    {
        $owned = File::factory()->create(['related_entity_type' => 'member', 'related_entity_id' => Member::factory()->create()->getKey()]);
        $public = File::factory()->create(['explicit_visibility' => File::VISIBILITY_PUBLIC]);
        // The OpenPNE 3 admin image manager's naming, carried verbatim by the upgrade.
        $adminImage = File::factory()->create(['name' => 'admin_logo_1300000000']);

        $this->artisan('openpne:prune-ownerless-files')
            ->expectsOutputToContain('No ownerless files to prune.')
            ->assertSuccessful();

        foreach ([$owned, $public, $adminImage] as $kept) {
            $this->assertDatabaseHas('files', ['id' => $kept->id]);
        }
    }

    public function test_a_dry_run_counts_rows_and_bytes_and_deletes_nothing(): void
    {
        File::factory()->create(['byte_size' => 1234]);
        File::factory()->create(['byte_size' => 6]);

        $this->artisan('openpne:prune-ownerless-files', ['--dry-run' => true])
            ->expectsOutputToContain('2 ownerless file(s), 1240 bytes, would be pruned.')
            ->assertSuccessful();

        $this->assertSame(2, File::count());
    }

    /** @return array<string, array{class-string<Model>}> */
    public static function owners(): array
    {
        return [
            'member' => [Member::class],
            'diary' => [Diary::class],
            'diary comment' => [DiaryComment::class],
            'group' => [Group::class],
            'topic' => [GroupTopic::class],
            'topic comment' => [GroupTopicComment::class],
            'event' => [GroupEvent::class],
            'event comment' => [GroupEventComment::class],
            'banner image' => [BannerImage::class],
            'reaction' => [SiteReaction::class],
            'sticker' => [Sticker::class],
            'direct message' => [DirectMessage::class],
            'timeline post' => [TimelinePost::class],
            'talk message' => [GroupMessage::class],
        ];
    }

    /** @param  class-string<Model>  $class */
    #[DataProvider('owners')]
    public function test_a_file_goes_only_once_its_owner_row_is_gone(string $class): void
    {
        $owner = $class::factory()->create();
        $aliases = array_keys(Relation::morphMap(), $class, true);
        $this->assertNotEmpty($aliases);
        $files = array_map(fn (string $alias): File => $this->ownedBy($alias, (int) $owner->getKey()), $aliases);

        $this->artisan('openpne:prune-ownerless-files')->assertSuccessful();
        foreach ($files as $file) {
            $this->assertModelExists($file);
        }

        // Past the model, so no observer deletes the files first.
        DB::table($owner->getTable())->where($owner->getKeyName(), $owner->getKey())->delete();

        $this->artisan('openpne:prune-ownerless-files')->assertSuccessful();
        foreach ($files as $file) {
            $this->assertModelMissing($file);
        }
    }

    public function test_every_owner_type_of_the_morph_map_is_covered_above(): void
    {
        $this->assertEqualsCanonicalizing(
            array_values(array_unique(Relation::morphMap())),
            array_column(array_values(self::owners()), 0),
        );
    }

    public function test_a_gone_owner_does_not_release_a_public_an_admin_or_a_still_referenced_file(): void
    {
        $gone = 999_999;
        $public = $this->ownedBy('member', $gone, ['explicit_visibility' => File::VISIBILITY_PUBLIC]);
        $adminImage = $this->ownedBy('member', $gone, ['name' => 'admin_logo_1300000000']);
        $avatar = $this->ownedBy('diary', $gone);
        MemberImage::create(['member_id' => Member::factory()->create()->getKey(), 'file_id' => $avatar->getKey()]);
        $unowned = File::factory()->create();
        Group::factory()->create(['file_id' => $unowned->getKey()]);

        $this->artisan('openpne:prune-ownerless-files')
            ->expectsOutputToContain('No ownerless files to prune.')
            ->assertSuccessful();

        foreach ([$public, $adminImage, $avatar, $unowned] as $kept) {
            $this->assertModelExists($kept);
        }
    }

    public function test_an_upload_box_file_goes_once_its_member_is_gone(): void
    {
        $member = Member::factory()->create();
        $file = $this->ownedBy('member', (int) $member->getKey());
        DB::table('member_uploads')->insert(['file_id' => $file->getKey(), 'created_at' => now()]);

        $this->artisan('openpne:prune-ownerless-files')->assertSuccessful();
        $this->assertModelExists($file);

        DB::table('members')->where('id', $member->getKey())->delete();

        $this->artisan('openpne:prune-ownerless-files')->assertSuccessful();
        $this->assertModelMissing($file);
        $this->assertDatabaseEmpty('member_uploads');
    }

    public function test_a_restart_that_stopped_while_emptying_a_finished_site_refuses_the_sweep(): void
    {
        config(['session.driver' => 'array']);
        $member = Member::factory()->create();
        $file = $this->ownedBy('member', (int) $member->getKey());
        UpgradeState::create(['step_key' => UpgradeRunner::RUN_KEY, 'status' => UpgradeState::STATUS_COMPLETED]);
        $runner = new UpgradeRunner(new InsertSelectCompiler);
        // The owners' table is emptied, then the connection is lost before the reset reaches its end.
        $stop = true;
        DB::listen(function (QueryExecuted $query) use (&$stop): void {
            if ($stop && preg_match('/^delete from .members.$/', $query->sql) === 1) {
                throw new RuntimeException('stopped');
            }
        });

        try {
            $runner->reset();
            $this->fail('The reset was not stopped.');
        } catch (RuntimeException $e) {
            $this->assertSame('stopped', $e->getMessage());
        }
        $this->assertModelMissing($member);

        $this->assertSame(ResumeVerdict::BLOCKED, $runner->resumeVerdict()->verdict);
        $this->assertSame(UpgradeStatus::BLOCKED, UpgradeStatus::read($runner)->status);
        $this->assertModelExists($file);
        $this->artisan('openpne:prune-ownerless-files')->expectsOutputToContain('Nothing was deleted.')->assertFailed();
        $this->assertModelExists($file);

        $stop = false;
        $runner->reset();
        $this->assertSame(ResumeVerdict::FRESH, $runner->resumeVerdict()->verdict);
    }

    public function test_a_link_card_picture_and_an_unknown_owner_type_are_kept(): void
    {
        $card = $this->ownedBy(LinkCardImage::RELATED_TYPE, 999_999);
        $unknown = $this->ownedBy('somethingNewer', 999_999);

        $this->artisan('openpne:prune-ownerless-files')->assertSuccessful();

        $this->assertModelExists($card);
        $this->assertModelExists($unknown);
    }

    public function test_the_references_are_every_foreign_key_onto_files(): void
    {
        $schema = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) ? DB::connection()->getDatabaseName() : null;
        $found = [];
        foreach (Schema::getTables($schema) as $table) {
            foreach (Schema::getForeignKeys($table['name']) as $key) {
                if ($key['foreign_table'] === 'files' && ! in_array($table['name'], ['file_bin', 'member_uploads'], true)) {
                    $found[] = $table['name'].'.'.implode(',', $key['columns']);
                }
            }
        }

        $listed = array_map(
            fn (string $table, string $column): string => "{$table}.{$column}",
            array_keys(PruneOwnerlessFilesCommand::REFERENCES),
            array_values(PruneOwnerlessFilesCommand::REFERENCES),
        );
        $this->assertEqualsCanonicalizing($found, $listed);
    }

    public function test_an_unfinished_upgrade_refuses_the_sweep_and_a_finished_one_does_not(): void
    {
        $file = $this->ownedBy('diary', 999_999);
        UpgradeState::create(['step_key' => 'FileUpgrade', 'status' => UpgradeState::STATUS_COMPLETED]);

        foreach ([[], ['--dry-run' => true]] as $options) {
            $this->artisan('openpne:prune-ownerless-files', $options)
                ->expectsOutputToContain('Nothing was deleted.')
                ->assertFailed();
        }
        $this->assertModelExists($file);

        UpgradeState::create(['step_key' => UpgradeRunner::RUN_KEY, 'status' => UpgradeState::STATUS_COMPLETED]);

        $this->artisan('openpne:prune-ownerless-files')->assertSuccessful();
        $this->assertModelMissing($file);
    }

    public function test_a_dry_run_counts_by_the_kind_of_owner(): void
    {
        File::factory()->create(['byte_size' => 5]);
        $this->ownedBy('member', 999_999, ['byte_size' => 7]);
        $this->ownedBy('member', 999_998, ['byte_size' => 8]);

        $this->artisan('openpne:prune-ownerless-files', ['--dry-run' => true])
            ->expectsOutputToContain('3 ownerless file(s), 20 bytes, would be pruned.')
            ->expectsOutputToContain('no owner recorded: 1 file(s), 5 bytes')
            ->expectsOutputToContain('member that no longer exists: 2 file(s), 15 bytes')
            ->assertSuccessful();

        $this->assertSame(3, File::count());
    }

    /** @param  array<string, mixed>  $attributes */
    private function ownedBy(string $type, int $id, array $attributes = []): File
    {
        return File::factory()->create($attributes + ['related_entity_type' => $type, 'related_entity_id' => $id]);
    }
}
