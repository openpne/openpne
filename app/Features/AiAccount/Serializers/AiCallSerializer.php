<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Serializers;

use App\Features\AiAccount\Calls\CallAct;
use App\Features\AiAccount\Calls\CallBrief;
use App\Features\AiAccount\Calls\CallCredential;
use App\Features\AiAccount\Calls\DestinationKind;
use App\Jobs\DeliverAiCall;
use App\Models\AiCall;
use App\Models\AiCallDestination;
use App\Models\GroupMember;
use App\Models\Member;
use App\Support\Feature;

/** The page's panel on calls. The address and the key stay out: whoever holds them can post there. */
class AiCallSerializer
{
    private const SHOWN = 5;

    /** @return array<string, mixed> */
    public static function panel(Member $aiAccount): array
    {
        $own = AiCallDestination::where('member_id', $aiAccount->getKey())->ownersOwn()->first();
        if ($own?->isReadable() === false) {
            $own = null;
        }

        return [
            'brief' => CallBrief::for($aiAccount),
            'destination' => $own === null ? null : [
                'kind' => $own->kind->value,
                'host' => (string) parse_url($own->url, PHP_URL_HOST),
                'state' => match (true) {
                    $own->paused_at === null => 'on',
                    $own->isUnconfirmed() => 'unconfirmed',
                    $own->failures >= DeliverAiCall::PAUSED_AFTER => 'paused',
                    default => 'gone',
                },
            ],
            'subscriptions' => AiCallDestination::where('member_id', $aiAccount->getKey())->where('kind', DestinationKind::Subscription)->listening()
                ->with('member')->get()->filter(fn (AiCallDestination $one): bool => $one->isReadable() && CallCredential::isLive($one))
                ->map(fn (AiCallDestination $one): string => (string) parse_url($one->url, PHP_URL_HOST))->unique()->values()->all(),
            'byAi' => (bool) $aiAccount->is_callable_by_ai,
            'hearing' => self::hearing($aiAccount),
            'recent' => AiCall::where('member_id', $aiAccount->getKey())->with(['caller', 'deliveries'])->orderByDesc('id')->limit(self::SHOWN)->get()
                ->map(fn (AiCall $call): array => [
                    'id' => $call->id,
                    'place' => match ($call->act) {
                        CallAct::Wrote => $call->place->label(),
                        CallAct::Reacted => __('Reaction to what it wrote'),
                        CallAct::Voted => __('Answer to its poll'),
                    },
                    'caller' => $call->caller?->name,
                    'at' => $call->created_at->toIso8601String(),
                    'outcome' => self::outcome($call),
                ])->all(),
        ];
    }

    /** @return list<array{id: int, name: string, on: bool}> the groups its owner is in too: nowhere else is there an owner to hear */
    private static function hearing(Member $aiAccount): array
    {
        if (! Feature::Group->enabled()) {
            return [];
        }

        return GroupMember::where('member_id', $aiAccount->getKey())
            ->whereIn('group_id', GroupMember::where('member_id', $aiAccount->owner_member_id)->select('group_id'))
            ->with('group')->orderBy('group_id')->get()
            ->map(fn (GroupMember $seat): array => ['id' => (int) $seat->group_id, 'name' => $seat->group->name, 'on' => $seat->hears_owner])
            ->values()->all();
    }

    private static function outcome(AiCall $call): string
    {
        if ($call->held !== null) {
            return $call->held->label();
        }
        $delivery = $call->deliveries->sortBy('delivered_at')->last();

        return match (true) {
            $delivery === null => __('Nowhere to pass it on to'),
            $delivery->delivered_at !== null => __('Passed on'),
            $delivery->given_up_at !== null => is_numeric($delivery->result) ? __('It answered with the error :status.', ['status' => $delivery->result]) : __('Could not be passed on'),
            $delivery->result !== null => __('No answer yet; it will be tried again'),
            default => __('Being passed on'),
        };
    }
}
