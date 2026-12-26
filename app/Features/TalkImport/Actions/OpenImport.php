<?php

declare(strict_types=1);

namespace App\Features\TalkImport\Actions;

use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTalk\TalkReadCursor;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\TalkImport\ImportSource;
use App\Models\Group;
use App\Models\Member;
use App\Models\TalkImport;
use App\Support\ViewerRelations;
use Illuminate\Support\Facades\DB;

/** Makes the group a conversation goes into: closed, since its people spoke to one another and to nobody else. */
class OpenImport
{
    public function __invoke(Member $administrator, ImportSource $source, string $key, string $name): TalkImport
    {
        $import = DB::transaction(static function () use ($administrator, $source, $key, $name): TalkImport {
            $group = Group::create([
                'name' => $name,
                'register_policy' => JoinPolicy::Approval,
                'topic_read_access' => TopicReadAccess::MembersOnly,
            ]);
            $group->members()->forceCreate([
                'member_id' => $administrator->getKey(),
                'role' => GroupRole::Admin,
                // Now: nothing said before today arrives as unread.
                ...TalkReadCursor::snapshot((int) $group->getKey()),
            ]);

            return TalkImport::create(['group_id' => $group->getKey(), 'source' => $source, 'origin' => ImportSource::origin($key)]);
        });
        ViewerRelations::flush();

        return $import->setRelation('group', $import->group()->first());
    }
}
