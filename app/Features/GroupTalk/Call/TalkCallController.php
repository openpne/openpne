<?php

declare(strict_types=1);

namespace App\Features\GroupTalk\Call;

use App\Features\GroupTalk\Actions\CreateGroupMessage;
use App\Features\GroupTalk\GroupTalkAccess;
use App\Http\Controllers\Controller;
use App\Live\LiveHub;
use App\Models\Group;
use App\Models\Member;
use App\Models\TalkCallPerson;
use App\Support\SiteLocale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/** docs/internals/talk-calls.md */
class TalkCallController extends Controller
{
    /** A call that is left and begun again at once is not said twice. */
    private const SAID_SECONDS = 300;

    public function join(Group $group, CreateGroupMessage $say): JsonResponse
    {
        $viewer = $this->member($group);
        $joined = TalkCall::join($group, $viewer);
        if ($joined === null) {
            return response()->json(['reason' => 'full', 'most' => TalkCall::MOST_PEOPLE], 409);
        }

        [$person, $first] = $joined;
        // An ordinary message, so that it is notified as each member chose for this talk.
        if ($first && Cache::add("talk-call-said:{$group->getKey()}", true, self::SAID_SECONDS)) {
            $say($viewer, $group, __('Started a call. You can join it from this talk.', locale: SiteLocale::default()));
        }

        return response()->json([
            'person' => $person->id,
            'people' => TalkCall::serialize($group),
            'servers' => CallSettings::servers(),
            'pace' => config('openpne.calls.pace'),
            'live' => LiveHub::ticket(TalkCall::topic($person->id), $viewer),
        ]);
    }

    /** Asked again and again while the call lasts: what this browser says, answered with what it was told. */
    public function exchange(Request $request, Group $group, int $person): JsonResponse
    {
        $viewer = $this->member($group);
        $sent = $request->validate([
            'read' => ['required', 'integer', 'min:0'],
            'live' => ['boolean'],
            'signals' => ['present', 'array', 'max:12'],
            'signals.*.to' => ['required', 'integer'],
            'signals.*.body' => ['required', 'string', 'max:20000'],
        ]);
        // Gone too when the member joined on another device.
        $person = TalkCallPerson::query()->whereKey($person)->where('group_id', $group->getKey())->where('member_id', $viewer->getKey())->first();
        abort_if($person === null, 410);

        TalkCall::say($person, (int) $sent['read'], array_map(fn (array $signal): array => ['to' => (int) $signal['to'], 'body' => $signal['body']], $sent['signals']));

        return response()->json([
            'people' => TalkCall::serialize($group),
            'signals' => TalkCall::heard($person),
            ...($request->boolean('live') ? ['live' => LiveHub::ticket(TalkCall::topic($person->id), $viewer)] : []),
        ]);
    }

    public function leave(Group $group, int $person): Response
    {
        $person = TalkCallPerson::query()->whereKey($person)->where('group_id', $group->getKey())->where('member_id', $this->viewer()->getKey())->first();
        if ($person !== null) {
            TalkCall::leave($person);
        }

        return response()->noContent();
    }

    private function member(Group $group): Member
    {
        abort_unless(CallSettings::enabled() && GroupTalkAccess::canPost($group, $this->viewer()), 404);

        return $this->viewer();
    }
}
