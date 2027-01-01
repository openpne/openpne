<?php

declare(strict_types=1);

namespace App\Features\Post;

use App\Features\GroupTalk\TalkReactionVersion;
use App\Models\GroupMessage;
use App\Models\Post;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Every write that touches a post's reactions, votes or thread takes this first, inside a transaction, and holds it until the commit:
 * the root exclusively, then the post when it is under one; for talk its group, whose row orders the reaction versions.
 * All are locking reads, so under REPEATABLE READ they see the latest committed row rather than the snapshot.
 */
final class PostLock
{
    /**
     * False when the post is gone. A shared hold still excludes the reaction writers without waiting on another member's
     * in-flight reply, which holds the root shared through its foreign key.
     */
    public static function hold(Post $post, bool $shared = false): bool
    {
        $kind = $post::KIND;
        if ($kind === PostKind::Talk) {
            return self::live(DB::table('groups')->where('id', $post->group_id), $shared)
                && self::live($kind->rows()->where('id', $post->getKey())->where('group_id', $post->group_id), $shared);
        }
        $under = $post->under();
        $root = $under === null ? $kind : $kind->parent();
        $held = $root->rows()->where('id', $under ?? $post->getKey());
        if ($root->parentColumn() !== null) {
            $held->whereNull($root->parentColumn());
        }

        return self::live($held, $shared)
            && ($under === null || self::live($kind->rows()->where('id', $post->getKey())->where($kind->parentColumn(), $under), $shared));
    }

    /** Said under the hold of a change to what hangs on the post. Only an open talk polls, so only its watermark moves. */
    public static function touched(Post $post): void
    {
        if ($post instanceof GroupMessage) {
            TalkReactionVersion::bump($post);
        }
    }

    private static function live(Builder $row, bool $shared): bool
    {
        return ($shared ? $row->sharedLock() : $row->lockForUpdate())->value('id') !== null;
    }
}
