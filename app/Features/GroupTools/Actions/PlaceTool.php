<?php

declare(strict_types=1);

namespace App\Features\GroupTools\Actions;

use App\Models\Group;
use App\Models\GroupTool;
use App\Models\Member;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PlaceTool
{
    /** In one group, so that its list stays one a person can look over. */
    public const MOST_TOOLS = 30;

    /** @param  array<string, mixed>  $tool  its name and its HTML */
    public function __invoke(Group $group, Member $member, array $tool): GroupTool
    {
        return DB::transaction(function () use ($group, $member, $tool): GroupTool {
            Group::whereKey($group->getKey())->lockForUpdate()->firstOrFail();
            if ($group->tools()->count() >= self::MOST_TOOLS) {
                throw ValidationException::withMessages(['name' => __('This %community% has no room for another mini app. Delete one first.')]);
            }

            return $group->tools()->create([...$tool, 'member_id' => $member->getKey(), 'html_changed_at' => now()]);
        });
    }
}
