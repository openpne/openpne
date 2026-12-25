<?php

declare(strict_types=1);

namespace App\Features\AiAccount\Actions;

use App\Features\AiAccount\Calls\CallSender;
use App\Features\AiAccount\Calls\DestinationKind;
use App\Models\AiCallDestination;
use App\Models\Member;
use Illuminate\Support\Facades\DB;

/** Puts one destination in the place of the one the owner had. */
class SetCallDestination
{
    /** @return ?string the signing key to show once; a Claude task has the token the owner brought instead */
    public function __invoke(Member $aiAccount, string $url, #[\SensitiveParameter] ?string $token): ?string
    {
        $kind = CallSender::kindOf($url);
        $made = $kind === DestinationKind::Webhook ? CallSender::newSecret() : null;

        DB::transaction(function () use ($aiAccount, $kind, $url, $token, $made): void {
            Member::whereKey($aiAccount->getKey())->lockForUpdate()->first();
            AiCallDestination::where('member_id', $aiAccount->getKey())->ownersOwn()->delete();
            AiCallDestination::create([
                'member_id' => $aiAccount->getKey(), 'kind' => $kind, 'url' => $url, 'secret' => $made ?? (string) $token,
                'paused_at' => $made !== null ? now() : null,
            ]);
        });

        return $made;
    }
}
