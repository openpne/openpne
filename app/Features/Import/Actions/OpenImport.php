<?php

declare(strict_types=1);

namespace App\Features\Import\Actions;

use App\Features\Group\GroupRole;
use App\Features\Group\JoinPolicy;
use App\Features\GroupTalk\TalkReadCursor;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Import\Origin;
use App\Models\Group;
use App\Models\ImportedGroup;
use App\Models\Member;
use App\Support\ViewerRelations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Makes the group that another service's goes into: closed, since its people wrote to one another and to nobody else. */
class OpenImport
{
    public function __invoke(Member $administrator, string $source, string $id, string $name): ImportedGroup
    {
        $import = DB::transaction(static function () use ($administrator, $source, $id, $name): ImportedGroup {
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

            return ImportedGroup::create(['group_id' => $group->getKey(), 'source' => Str::trim($source), 'origin' => Origin::group($source, $id)]);
        });
        ViewerRelations::flush();

        return $import->setRelation('group', $import->group()->first());
    }
}
