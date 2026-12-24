<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Files\AnimationProbe;
use App\Files\CanonicalUnavailableException;
use App\Files\ImageCache;
use App\Files\ImageCachePublishException;
use App\Files\ImageFacts;
use App\Files\ImageProcessor;
use App\Files\ImageProcessorUnavailableException;
use App\Models\File;
use Carbon\Exceptions\InvalidFormatException;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * A picture the processor refused stays refused until `--retry-failed` or `rebuild` asks again, so
 * raising a limit does nothing by itself (docs/internals/images.md, "files.width / files.height").
 */
class ImageCacheCommand extends Command
{
    protected $signature = 'openpne:image-cache
        {action : status, warm, rebuild or prune}
        {--retry-failed : with warm, ask the processor again about the pictures it once refused}
        {--limit= : with warm, stop once this many pictures were made}
        {--days= : with prune, also the full-size copies made more than this many days ago}
        {--dry-run : with prune, count without deleting}
        {--since= : only pictures stored on or after this date}';

    protected $description = 'Inspect, warm, rebuild or prune the derived files of every stored picture, newest first';

    private const ROWS_TO_LIST = 20;

    /** A century; a count far past it overflows into a date to come, before which everything was made. */
    private const MOST_DAYS = 36500;

    /** Refused writes or outages in a row that end the run: a full disk or a processor down, not one row's own failure. */
    private const FAILURE_STREAK_TO_STOP = 3;

    public function handle(ImageCache $cache, ImageProcessor $processor): int
    {
        return match ($this->argument('action')) {
            'status' => $this->scoped(fn (Builder $pictures): int => $this->status($pictures, $cache)),
            'warm', 'rebuild' => $this->scoped(fn (Builder $pictures, ?int $limit): int => $this->warm(
                $pictures, $limit, $cache, $processor->preservesAnimation(), retryFailed: (bool) $this->option('retry-failed'), rebuild: $this->argument('action') === 'rebuild',
            )),
            'prune' => $this->scoped(fn (Builder $pictures): int => $this->prune($pictures, $cache)),
            default => $this->unknownAction(),
        };
    }

    private function status(Builder $pictures, ImageCache $cache): int
    {
        $total = $warm = $refused = $cold = $unshown = $animated = $unknown = 0;
        $refusedRows = $unshownRows = [];

        $pictures->chunkById(200, function (Collection $chunk) use ($cache, &$total, &$warm, &$refused, &$cold, &$unshown, &$animated, &$unknown, &$refusedRows, &$unshownRows): void {
            foreach ($chunk as $file) {
                $total++;

                if ($file->imageFormat() === null) {
                    $unshown++;
                    $this->remember($unshownRows, $file, (string) $file->type);

                    continue;
                }

                $animated += $file->animated === true ? 1 : 0;
                $unknown += $file->animated === null ? 1 : 0;

                if ($cache->hasCanonical($file)) {
                    $warm++;
                } elseif (($reason = $cache->refusal($file)) !== null) {
                    $refused++;
                    $this->remember($refusedRows, $file, $reason);
                } else {
                    $cold++;
                }
            }
        });

        $this->line("Pictures: {$total}");
        $this->line("  canonical: {$warm}");
        $this->line("  cold:      {$cold}  (made on first view, or by `openpne:image-cache warm`)");
        $this->line("  refused:   {$refused}".($refused > 0 ? '  (`openpne:image-cache warm --retry-failed` asks again, e.g. after raising a limit)' : ''));
        $this->listRows($refusedRows, $refused);
        $this->line("  unshown:   {$unshown}".($unshown > 0 ? '  (stored under an image type this version does not show as a picture)' : ''));
        $this->listRows($unshownRows, $unshown);
        $this->line("  animated:  {$animated}  (recorded as animating)");
        $this->line("  unknown:   {$unknown}  (whether it animates is not recorded; a first view or `openpne:image-cache warm` records it where the picture can be read, for a GIF or WebP only under a processor that keeps frames, and never for a GIF over ".(AnimationProbe::maxGifWalkBytes() >> 10).' KB)');

        return self::SUCCESS;
    }

    private function prune(Builder $pictures, ImageCache $cache): int
    {
        // `--days` with nothing after it is null too, and must not pass for a run without it.
        $days = $this->input->hasParameterOption('--days', true) ? (string) $this->option('days') : null;
        $dryRun = (bool) $this->option('dry-run');

        if ($days !== null && (! ctype_digit($days) || (int) $days < 1 || (int) $days > self::MOST_DAYS)) {
            $this->error("--days [{$days}] is not a number of days from 1 to ".self::MOST_DAYS.'.');

            return self::FAILURE;
        }

        $madeBefore = $days === null ? null : now()->subDays((int) $days)->getTimestamp();
        $n = ['files' => 0, 'bytes' => 0, 'failed' => 0];
        $failedRows = [];
        $failed = 0;

        $pictures->chunkByIdDesc(200, function (Collection $chunk) use ($cache, $madeBefore, $dryRun, &$n, &$failedRows, &$failed): void {
            foreach ($chunk as $file) {
                try {
                    $pruned = $cache->prune($file, $madeBefore, $dryRun);
                } catch (Throwable $e) {
                    // A view or a delete that took a file away under the walk; the next run finds what is left.
                    $failed++;
                    $this->remember($failedRows, $file, $e->getMessage());

                    continue;
                }

                foreach ($pruned as $key => $value) {
                    $n[$key] += $value;
                }

                if ($pruned['failed'] > 0) {
                    $failed++;
                    $this->remember($failedRows, $file, 'the cache disk refused the delete');
                }
            }
        });

        $this->info(sprintf('%s %d file(s), %.1f MB.', $dryRun ? 'Would prune' : 'Pruned', $n['files'], $n['bytes'] / (1024 * 1024)));

        if ($failed > 0) {
            $this->line("  pictures not pruned: {$failed}");
            $this->listRows($failedRows, $failed);
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @param  Closure(Builder, ?int): int  $run */
    private function scoped(Closure $run): int
    {
        $pictures = $this->images();
        $limit = $this->option('limit');
        $since = $this->option('since');

        if ($this->argument('action') !== 'prune' && ($this->option('dry-run') || $this->input->hasParameterOption('--days', true))) {
            $this->error('--days and --dry-run are for prune only.');

            return self::FAILURE;
        }

        if ($limit !== null && $this->argument('action') !== 'warm') {
            $this->error('--limit is for warm only: rebuild starts over from the newest picture, so a limit would never pass it.');

            return self::FAILURE;
        }

        if ($limit !== null && (! ctype_digit($limit) || (int) $limit < 1)) {
            $this->error("--limit [{$limit}] is not a positive count.");

            return self::FAILURE;
        }

        if ($since !== null) {
            try {
                if ($since === '') {
                    throw new InvalidFormatException('empty');
                }

                $pictures->where('created_at', '>=', Carbon::parse($since));
            } catch (InvalidFormatException) {
                $this->error("--since [{$since}] is not a date.");

                return self::FAILURE;
            }
        }

        return $run($pictures, $limit === null ? null : (int) $limit);
    }

    /** $limit counts pictures made: a refusal or a failure is not progress, so counting it could leave a run stuck on the same rows. */
    private function warm(Builder $pictures, ?int $limit, ImageCache $cache, bool $keepsFrames, bool $retryFailed, bool $rebuild): int
    {
        $n = ['done' => 0, 'facts' => 0, 'refused' => 0, 'skipped' => 0, 'unavailable' => 0, 'unreadable' => 0, 'unwritten' => 0, 'unshown' => 0];
        $failedRows = $unshownRows = [];
        $streak = 0;
        $stopped = false;
        $limited = false;

        $pictures->chunkByIdDesc(200, function (Collection $chunk) use ($cache, $keepsFrames, $retryFailed, $rebuild, $limit, &$n, &$failedRows, &$unshownRows, &$streak, &$stopped, &$limited): bool {
            foreach ($chunk as $file) {
                if ($file->imageFormat() === null) {
                    $n['unshown']++;
                    $this->remember($unshownRows, $file, (string) $file->type);

                    continue;
                }

                if (! $rebuild && $cache->hasCanonical($file)) {
                    $n['facts'] += $this->recordMissingFacts($file, $keepsFrames, fn (): string => $cache->canonical($file), fn (): ?int => $cache->canonicalSize($file)) ? 1 : 0;

                    continue;
                }

                if (! $rebuild && ! $retryFailed && $cache->refusal($file) !== null) {
                    $n['skipped']++;

                    continue;
                }

                if ($limit !== null && $n['done'] >= $limit) {
                    $limited = true;

                    return false;
                }

                try {
                    $canonical = $rebuild ? $cache->rebuild($file) : $cache->warm($file);
                } catch (CanonicalUnavailableException) {
                    $n['refused']++;

                    continue;
                } catch (ImageProcessorUnavailableException) {
                    $n['unavailable']++;

                    if (++$streak >= self::FAILURE_STREAK_TO_STOP) {
                        $stopped = true;

                        return false;
                    }

                    continue;
                } catch (ImageCachePublishException $e) {
                    // Rebuild has discarded before it writes, so a disk refusing everything must not be walked to the end.
                    $n['unwritten']++;
                    $this->remember($failedRows, $file, $e->getMessage());

                    if (++$streak >= self::FAILURE_STREAK_TO_STOP) {
                        $stopped = true;

                        return false;
                    }

                    continue;
                } catch (Throwable $e) {
                    $n['unreadable']++;
                    $this->remember($failedRows, $file, $e->getMessage());

                    continue;
                }

                $streak = 0;
                $n['done']++;
                $n['facts'] += ImageFacts::record($file, $canonical) ? 1 : 0;
            }

            return true;
        });

        $this->info(sprintf('%s %d picture(s), recorded facts for %d.%s', $rebuild ? 'Rebuilt' : 'Warmed', $n['done'], $n['facts'], $limited ? " Stopped at --limit {$limit}; the next run goes on from there." : ''));
        $this->line("  refused:     {$n['refused']}  (remembered; `warm --retry-failed` asks again)");
        $this->line("  skipped:     {$n['skipped']}  (refused before; pass --retry-failed)");
        $this->line("  unavailable: {$n['unavailable']}  (processor down; nothing remembered)");
        if ($stopped) {
            $this->line('  the run stopped after '.self::FAILURE_STREAK_TO_STOP.' failures in a row');
        }
        $this->line("  unreadable:  {$n['unreadable']}  (the stored bytes could not be read)");
        $this->line("  unwritten:   {$n['unwritten']}  (the cache disk refused the write)");
        $this->listRows($failedRows, $n['unreadable'] + $n['unwritten']);
        $this->line("  unshown:     {$n['unshown']}  (stored under an image type this version does not show as a picture)");
        $this->listRows($unshownRows, $n['unshown']);

        return $n['unavailable'] + $n['unreadable'] + $n['unwritten'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * From a canonical already on the disk: only what the row lacks, read from the bytes.
     *
     * @param  callable(): string  $canonical
     * @param  callable(): ?int  $canonicalSize
     */
    private function recordMissingFacts(File $file, bool $keepsFrames, callable $canonical, callable $canonicalSize): bool
    {
        $type = (string) $file->type;
        $missingSize = $file->width === null || $file->height === null;
        // A format that never animates needs no bytes read to say so, and a canonical the probe would not walk is not read for it.
        $missingAnimated = $file->animated === null && AnimationProbe::mayAnimate($type) && $keepsFrames
            && (($size = $canonicalSize()) === null || AnimationProbe::wouldWalk($type, $size));
        $facts = $file->animated === null && ! AnimationProbe::mayAnimate($type) ? ['animated' => false] : [];

        if (! $missingSize && ! $missingAnimated) {
            return ImageFacts::write($file, $facts);
        }

        try {
            $bytes = $canonical();
        } catch (Throwable) {
            return false;
        }

        if ($missingSize && ($size = @getimagesizefromstring($bytes)) !== false && $size[0] >= 1 && $size[1] >= 1) {
            $facts += ['width' => (int) $size[0], 'height' => (int) $size[1]];
        }

        if ($missingAnimated && ($animated = AnimationProbe::of($bytes, $type)) !== null) {
            $facts['animated'] = $animated;
        }

        return ImageFacts::write($file, $facts);
    }

    /** @return Builder<File> */
    private function images(): Builder
    {
        return File::query()->where('type', 'like', 'image/%');
    }

    /** @param  list<string>  $listed */
    private function remember(array &$listed, File $file, string $text): void
    {
        if (count($listed) < self::ROWS_TO_LIST) {
            $listed[] = "  #{$file->id} {$file->name}: {$text}";
        }
    }

    /** @param  list<string>  $listed */
    private function listRows(array $listed, int $total): void
    {
        foreach ($listed as $line) {
            $this->line($line);
        }

        if ($total > count($listed)) {
            $this->line('  … '.($total - count($listed)).' more');
        }
    }

    private function unknownAction(): int
    {
        $this->error('Unknown action ['.$this->argument('action').']; expected status, warm, rebuild or prune.');

        return self::FAILURE;
    }
}
