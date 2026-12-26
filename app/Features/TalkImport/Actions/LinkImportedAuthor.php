<?php

declare(strict_types=1);

namespace App\Features\TalkImport\Actions;

use App\Features\Group\GroupRole;
use App\Features\GroupTalk\TalkReadCursor;
use App\Models\GroupMessage;
use App\Models\ImportedAuthor;
use App\Models\Member;
use App\Support\ViewerRelations;
use Illuminate\Support\Facades\DB;

/**
 * Hands the messages of an imported author to the member they are, who joins the groups they spoke in; null takes the
 * messages back and leaves the memberships, which the member may have made their own by now.
 */
class LinkImportedAuthor
{
    public function __invoke(ImportedAuthor $author, ?Member $member): void
    {
        DB::transaction(static function () use ($author, $member): void {
            $locked = ImportedAuthor::query()->whereKey($author->getKey())->lockForUpdate()->firstOrFail();
            $locked->forceFill(['member_id' => $member?->getKey(), 'linked_at' => $member === null ? null : now()])->save();

            // Straight to the rows: a message's own time is when it was said, not when this was done.
            DB::table('group_messages')->where('imported_author_id', $locked->getKey())->update(['member_id' => $member?->getKey()]);

            if ($member === null) {
                return;
            }
            $now = now();
            foreach (GroupMessage::query()->where('imported_author_id', $locked->getKey())->distinct()->orderBy('group_id')->pluck('group_id') as $group) {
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
}
