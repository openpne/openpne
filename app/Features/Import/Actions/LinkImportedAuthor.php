<?php

declare(strict_types=1);

namespace App\Features\Import\Actions;

use App\Features\Group\GroupRole;
use App\Features\GroupTalk\TalkReadCursor;
use App\Features\Import\PostKind;
use App\Models\ImportedAuthor;
use App\Models\Member;
use App\Support\ViewerRelations;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Hands the posts of an imported author to the member they are, who joins the groups they wrote in; null takes the
 * posts back and leaves the memberships, which the member may have made their own by now.
 */
class LinkImportedAuthor
{
    public function __invoke(ImportedAuthor $author, ?Member $member): void
    {
        DB::transaction(static function () use ($author, $member): void {
            $locked = ImportedAuthor::query()->whereKey($author->getKey())->lockForUpdate()->firstOrFail();
            $locked->forceFill(['member_id' => $member?->getKey(), 'linked_at' => $member === null ? null : now()])->save();

            // Straight to the rows: a post's own time is when it was written, not when this was done.
            foreach (PostKind::cases() as $kind) {
                DB::table($kind->table())->where('imported_author_id', $locked->getKey())->update(['member_id' => $member?->getKey()]);
            }

            if ($member === null) {
                return;
            }
            $now = now();
            foreach (self::groups($locked) as $group) {
                DB::table('group_members')->insertOrIgnore([
                    'group_id' => $group,
                    'member_id' => $member->getKey(),
                    'role' => GroupRole::Member->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                    ...TalkReadCursor::snapshot((int) $group),
                ]);
                DB::table('group_join_requests')->where('group_id', $group)->where('member_id', $member->getKey())->delete();
            }
        }, attempts: 3);
        ViewerRelations::flush();
    }

    /** @return list<int> */
    private static function groups(ImportedAuthor $author): array
    {
        $in = static fn (string $table): Builder => DB::table($table)->where('imported_author_id', $author->getKey());

        return $in('group_messages')->select('group_id')
            ->union($in('group_topics')->select('group_id'))
            ->union(DB::table('group_topics')->whereIn('id', $in('group_topic_comments')->select('group_topic_id'))->select('group_id'))
            ->pluck('group_id')->map(static fn (int|string $id): int => (int) $id)->sort()->values()->all();
    }
}
