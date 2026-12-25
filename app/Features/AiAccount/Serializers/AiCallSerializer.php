<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Serializers;

use App\Features\AiAccount\Calls\CallBrief;
use App\Features\AiAccount\Calls\CallCredential;
use App\Features\AiAccount\Calls\DestinationKind;
use App\Models\AiCall;
use App\Models\AiCallDestination;
use App\Models\Member;

/** The page's panel on calls. The address and the key stay out: whoever holds them can post there. */
class AiCallSerializer
{
    private const SHOWN = 5;

    /** @return array<string, mixed> */
    public static function panel(Member $aiAccount): array
    {
        $own = AiCallDestination::where('member_id', $aiAccount->getKey())->ownersOwn()->first();

        return [
            'brief' => CallBrief::for($aiAccount),
            'destination' => $own === null ? null : [
                'kind' => $own->kind->value,
                'host' => (string) parse_url($own->url, PHP_URL_HOST),
                'state' => match (true) {
                    $own->paused_at === null => 'on',
                    $own->failures > 0 => 'paused',
                    default => 'unconfirmed',
                },
            ],
            'subscriptions' => AiCallDestination::where('member_id', $aiAccount->getKey())->where('kind', DestinationKind::Subscription)->listening()
                ->with('member')->get()->filter(CallCredential::isLive(...))
                ->map(fn (AiCallDestination $one): string => (string) parse_url($one->url, PHP_URL_HOST))->unique()->values()->all(),
            'byAi' => (bool) $aiAccount->is_callable_by_ai,
            'recent' => AiCall::where('member_id', $aiAccount->getKey())->with(['caller', 'deliveries'])->orderByDesc('id')->limit(self::SHOWN)->get()
                ->map(fn (AiCall $call): array => [
                    'id' => $call->id,
                    'place' => $call->place->label(),
                    'caller' => $call->caller?->name,
                    'at' => $call->created_at->toIso8601String(),
                    'outcome' => self::outcome($call),
                ])->all(),
        ];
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
            $delivery->attempts > 0 => __('No answer yet; it will be tried again'),
            default => __('Being passed on'),
        };
    }
}
