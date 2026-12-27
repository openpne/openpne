<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Features\Timeline\HashtagParser;
use App\Features\Timeline\TimelineThreadLock;
use App\Models\TimelinePost;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * See docs/internals/timeline.md, "Bodies the parser never saw".
 */
class BackfillTimelineHashtagsCommand extends Command
{
    protected $signature = 'openpne:timeline-backfill-hashtags';

    protected $description = 'Re-index every timeline post\'s #hashtags from its body';

    public function handle(): int
    {
        $posts = 0;
        $tags = 0;

        // Only a body with a marker can hold a tag, and most have none; a post that holds tags without
        // one is taken too, to drop them.
        TimelinePost::query()
            ->select('id', 'in_reply_to_id')
            ->where(fn (Builder $query) => $query
                ->whereLike('body', '%#%')
                ->orWhereLike('body', '%＃%')
                ->orWhereHas('tags'))
            ->chunkById(200, function (Collection $chunk) use (&$posts, &$tags): void {
                foreach ($chunk as $post) {
                    $posts++;
                    $tags += $this->reindex($post);
                }
            });

        $this->info("Indexed {$tags} hashtag(s) across the {$posts} post(s) with a # in them.");

        return self::SUCCESS;
    }

    private function reindex(TimelinePost $post): int
    {
        return DB::transaction(function () use ($post): int {
            // Its author may be editing it: the body and its mentions are read under the lock an edit takes.
            if (! TimelineThreadLock::hold($post)) {
                return 0;
            }
            $post = TimelinePost::findOrFail($post->getKey());
            $mentions = $post->mentions
                ->map(fn ($mention): array => ['offset' => $mention->offset, 'length' => $mention->length])
                ->all();

            $post->tags()->delete();

            $tags = HashtagParser::parse($post->body, $mentions);
            $post->tags()->createMany($tags);

            return count($tags);
        }, attempts: 3);
    }
}
