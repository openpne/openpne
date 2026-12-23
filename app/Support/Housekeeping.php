<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\AdminOperation;
use App\Models\AdminRoleInvite;
use App\Models\EmailChangeRequest;
use App\Models\InviteLink;
use App\Models\KnownBrowser;
use App\Models\OAuthConsentRequest;
use App\Models\ReauthEnding;
use App\Models\ReauthGrant;
use App\Models\RegistrationToken;
use App\Models\SecondFactorUndo;

/**
 * The daily cleanup a host without cron would otherwise never run: the scheduler's `model:prune` and
 * `openpne:prune-oauth` do the same work, so running both is harmless (docs/internals/runtime.md,
 * "Scheduled tasks").
 */
class Housekeeping
{
    /** The scheduler's daily `model:prune` sweeps the same list. */
    public const PRUNED = [RegistrationToken::class, EmailChangeRequest::class, AdminRoleInvite::class, InviteLink::class, ReauthGrant::class, ReauthEnding::class, OAuthConsentRequest::class, KnownBrowser::class, AdminOperation::class, SecondFactorUndo::class];

    /** @return int rows pruned */
    public function run(): int
    {
        $pruned = 0;
        foreach (self::PRUNED as $model) {
            // One statement per model; these rows have nothing to tear down, so pruneAll's row-by-row walk is not needed.
            $pruned += (new $model)->prunable()->delete();
        }

        return $pruned + PruneOAuth::run();
    }
}
