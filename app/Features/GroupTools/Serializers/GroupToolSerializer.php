<?php

declare(strict_types=1);

namespace App\Features\GroupTools\Serializers;

use App\Features\GroupTools\GroupToolAccess;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Models\Group;
use App\Models\GroupTool;
use App\Models\Member;

final class GroupToolSerializer
{
    /** @return list<array<string, mixed>> for the group's page as well */
    public static function rows(Group $group, Member $viewer): array
    {
        return array_values($group->tools()->select(['id', 'group_id', 'member_id', 'editor_id', 'name', 'sample', 'html_changed_at', 'created_at'])
            ->with(['member.avatar.file', 'editor'])->orderBy('id')->get()->map(fn (GroupTool $tool): array => [
                ...self::row($tool->setRelation('group', $group)),
                'canChange' => GroupToolAccess::canChange($tool, $viewer),
                'canDelete' => GroupToolAccess::canDelete($tool, $viewer),
            ])->all());
    }

    /** @return array<string, mixed> */
    public static function row(GroupTool $tool): array
    {
        return [
            'id' => (int) $tool->getKey(),
            'name' => $tool->name,
            'sample' => $tool->sample,
            'placedBy' => $tool->member === null ? null : MemberRefSerializer::ref($tool->member),
            'placedAt' => $tool->created_at->toIso8601String(),
            'changedBy' => $tool->editor?->name,
            'changedAt' => $tool->editor_id === null ? null : $tool->html_changed_at->toIso8601String(),
        ];
    }
}
