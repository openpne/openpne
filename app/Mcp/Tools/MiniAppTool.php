<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Features\GroupTools\GroupToolAccess;
use App\Features\GroupTools\ToolException;
use App\Models\GroupTool;
use App\Models\Member;
use App\Support\Feature;
use Laravel\Mcp\Response;

/** The mini apps of a group (docs/internals/group-tools.md), which the code calls tools: here that word is taken. */
abstract class MiniAppTool extends McpTool
{
    protected const REFUSED = 'No such group or mini app — or you are not a member of the group.';

    public function features(): array
    {
        return [Feature::GroupTools];
    }

    protected static function usable(Member $member, int $id): ?GroupTool
    {
        $found = GroupTool::query()->with(['group', 'member'])->find($id);

        return $found !== null && GroupToolAccess::canUse($found->group, $member) ? $found : null;
    }

    protected static function notKept(ToolException $why): Response
    {
        return Response::error(match ($why->getMessage()) {
            'changed' => 'Somebody changed that record after you read it. Nothing of this call was written. Read the mini app again and decide anew.',
            'gone' => 'Somebody has deleted that record or the mini app. Nothing of this call was written.',
            'rolled' => 'That record is a throw of dice, which nobody changes or deletes. Nothing of this call was written.',
            default => 'The mini app can keep no more. Nothing of this call was written.',
        });
    }
}
