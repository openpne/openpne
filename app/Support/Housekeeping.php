<?php

declare(strict_types=1);

namespace App\Support;

use App\Auth\External\AccountWatch;
use App\Models\AdminOperation;
use App\Models\AdminRoleInvite;
use App\Models\AiCall;
use App\Models\AiCallDestination;
use App\Models\AiProposal;
use App\Models\EmailChangeRequest;
use App\Models\GroupMessageSend;
use App\Models\InviteLink;
use App\Models\KnownBrowser;
use App\Models\McpWrite;
use App\Models\OAuthConsentRequest;
use App\Models\PasswordHelpRequest;
use App\Models\PasswordPage;
use App\Models\ReauthEnding;
use App\Models\ReauthGrant;
use App\Models\RegistrationToken;
use App\Models\SecondFactorUndo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The daily cleanup a host without cron would otherwise never run: the scheduler's `model:prune`,
 * `auth:clear-resets`, `openpne:prune-oauth` and `openpne:prune-notifications` do the same work, so running both is
 * harmless (docs/internals/runtime.md, "Scheduled tasks").
 */
class Housekeeping
{
    /** The scheduler's daily `model:prune` sweeps the same list. */
    public const PRUNED = [RegistrationToken::class, EmailChangeRequest::class, AdminRoleInvite::class, InviteLink::class, ReauthGrant::class, ReauthEnding::class, OAuthConsentRequest::class, KnownBrowser::class, AdminOperation::class, SecondFactorUndo::class, AiProposal::class, AiCall::class, AiCallDestination::class, PasswordHelpRequest::class, PasswordPage::class, GroupMessageSend::class, McpWrite::class];

    /** This runs in a member's request, after its answer: what is left waits for the next hour. */
    private const NOTIFICATION_SECONDS = 5.0;

    /** As above; what is left waits for the next day. */
    private const CACHE_SECONDS = 5.0;

    private const NOTIFICATIONS_DONE = 'housekeeping:notifications';

    /** @return int rows pruned */
    public function run(): int
    {
        $pruned = 0;
        foreach (self::PRUNED as $model) {
            // One statement per model; these rows have nothing to tear down, so pruneAll's row-by-row walk is not needed.
            $pruned += (new $model)->prunable()->delete();
        }

        // `auth:clear-resets`: a link expires within the hour, and its row holds an address its member may have left.
        $pruned += DB::table((string) config('auth.passwords.members.table'))
            ->where('created_at', '<', now()->subMinutes((int) config('auth.passwords.members.expire')))
            ->delete();

        AccountWatch::forgetUnasked();

        return $pruned + PruneOAuth::run() + PruneExpiredCache::run(self::CACHE_SECONDS);
    }

    /**
     * Asked for every hour, since a day's few seconds would not keep up on a large site. The walk
     * reads the whole table, so once it has reached the end it rests for a day.
     *
     * @return int rows pruned
     */
    public function pruneNotifications(): int
    {
        if (Cache::has(self::NOTIFICATIONS_DONE)) {
            return 0;
        }

        $run = PruneNotifications::run(self::NOTIFICATION_SECONDS);
        if ($run['finished']) {
            Cache::put(self::NOTIFICATIONS_DONE, true, now()->addDay());
        }

        return $run['removed'];
    }
}
