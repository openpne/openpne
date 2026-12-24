<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\File;
use App\Upgrade\InsertSelectCompiler;
use App\Upgrade\Runner\ResumeVerdict;
use App\Upgrade\Runner\UpgradeRunner;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * See docs/internals/file-storage.md, "Ownerless files".
 */
class PruneOwnerlessFilesCommand extends Command
{
    /**
     * Every foreign key onto `files` but file_bin's and member_uploads', which only describe the file and go
     * with it; a file one of these rows still names is kept, whatever its owner columns say.
     */
    public const REFERENCES = [
        'banner_images' => 'file_id',
        'diary_comment_images' => 'file_id',
        'diary_images' => 'file_id',
        'direct_message_files' => 'file_id',
        'group_covers' => 'file_id',
        'group_event_comment_images' => 'file_id',
        'group_event_images' => 'file_id',
        'group_message_images' => 'file_id',
        'group_topic_comment_images' => 'file_id',
        'group_topic_images' => 'file_id',
        'groups' => 'file_id',
        'link_cards' => 'image_file_id',
        'member_covers' => 'file_id',
        'member_images' => 'file_id',
        'site_reactions' => 'file_id',
        'stickers' => 'file_id',
        'timeline_post_images' => 'file_id',
    ];

    protected $signature = 'openpne:prune-ownerless-files
        {--dry-run : Report what would be deleted without deleting it}';

    protected $description = 'Delete files whose owner is gone or was never recorded, and nobody can read';

    public function handle(): int
    {
        // The upgrade writes `files` before the owners' tables, so until it finishes a missing owner means nothing.
        $verdict = (new UpgradeRunner(new InsertSelectCompiler))->resumeVerdict()->verdict;
        if (! in_array($verdict, [ResumeVerdict::FRESH, ResumeVerdict::COMPLETED], true)) {
            $this->error('The upgrade from OpenPNE 3 is not recorded as finished, so a file\'s owner may not have arrived yet. Nothing was deleted. See `php artisan openpne:upgrade-status`.');

            return self::FAILURE;
        }

        $found = $this->ownerless()
            ->toBase()
            ->selectRaw('related_entity_type, COUNT(*) AS files, SUM(byte_size) AS bytes')
            ->groupBy('related_entity_type')
            ->orderBy('related_entity_type')
            ->get();

        if ($found->isEmpty()) {
            $this->info('No ownerless files to prune.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $this->info("{$found->sum('files')} ownerless file(s), {$found->sum('bytes')} bytes, would be pruned.");
            foreach ($found as $row) {
                $owner = $row->related_entity_type === null ? 'no owner recorded' : "{$row->related_entity_type} that no longer exists";
                $this->line(OutputFormatter::escape("  {$owner}: {$row->files} file(s), {$row->bytes} bytes"));
            }

            return self::SUCCESS;
        }

        $deleted = 0;
        $bytes = 0;
        $this->ownerless()->chunkById(200, function ($files) use (&$deleted, &$bytes): void {
            foreach ($files as $file) {
                // Asked again per file: a long sweep must not act on an answer that has gone stale.
                // Deleted through the model so FileObserver removes the bytes and the image cache.
                if ($this->ownerless()->whereKey($file->getKey())->first()?->delete()) {
                    $deleted++;
                    $bytes += (int) $file->byte_size;
                }
            }
        });

        $this->info("Pruned {$deleted} ownerless file(s), {$bytes} bytes.");

        return self::SUCCESS;
    }

    /** @return Builder<File> */
    private function ownerless(): Builder
    {
        $query = File::query()
            ->where(function (Builder $q): void {
                $q->whereNull('related_entity_type');

                // Known aliases only: a type this build cannot resolve is kept, as is a link card's picture, which openpne:prune-link-cards sweeps.
                foreach (Relation::morphMap() as $alias => $class) {
                    $owner = new $class;
                    $q->orWhere(fn (Builder $gone) => $gone
                        ->where('related_entity_type', $alias)
                        ->whereNotNull('related_entity_id')
                        // The bare table, so no scope on the model can hide an owner that is there.
                        ->whereNotExists(fn (QueryBuilder $row) => $row->selectRaw('1')
                            ->from($owner->getTable())
                            ->whereColumn($owner->getQualifiedKeyName(), 'files.related_entity_id')));
                }
            })
            ->where(fn (Builder $q) => $q->whereNull('explicit_visibility')->orWhere('explicit_visibility', '!=', File::VISIBILITY_PUBLIC))
            // The admin_* names are OpenPNE 3 admin images that custom HTML/CSS reference by URL; the escape is not a backslash because MySQL reads one in a literal where SQLite does not.
            ->whereRaw("`name` NOT LIKE 'admin!_%' ESCAPE '!'");

        foreach (self::REFERENCES as $table => $column) {
            $query->whereNotExists(fn (QueryBuilder $row) => $row->selectRaw('1')
                ->from($table)
                ->whereColumn("{$table}.{$column}", 'files.id'));
        }

        return $query;
    }
}
