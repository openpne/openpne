<?php

declare(strict_types=1);

namespace App\Auth;

use App\Features\AiAccount\Calls\DestinationKind;
use Illuminate\Support\Facades\DB;

/**
 * Signs everyone out and ends every link and connection that opens the site by itself, for a site whose secrets may be
 * in other hands (docs/internals/security.md, "Replacing the site's keys"). Passwords, second factors and the reset codes members wrote down stay.
 */
final class EndEveryWayIn
{
    /** @return array{sessions: int, connections: int, invitations: int} */
    public static function now(): array
    {
        return DB::transaction(static function (): array {
            $sessions = SessionRevocation::revokeEveryone();
            foreach (['reauth_grants', 'oauth_consent_requests'] as $table) {
                DB::table($table)->delete();
            }

            $connections = DB::table('personal_access_tokens')->delete();
            foreach (['oauth_refresh_tokens', 'oauth_auth_codes', 'oauth_device_codes'] as $table) {
                DB::table($table)->delete();
            }
            $connections += DB::table('oauth_access_tokens')->delete();
            // A subscription ends with the connection that asked for it.
            DB::table('ai_call_destinations')->whereNotIn('kind', array_map(static fn (DestinationKind $kind) => $kind->value, DestinationKind::ownersOwn()))->delete();

            $invitations = DB::table('invite_links')->count() + DB::table('registration_tokens')->whereNull('invite_link_id')->count();
            foreach (['registration_tokens', 'invite_links', 'admin_role_invites', 'password_reset_tokens', 'email_change_requests', 'password_pages'] as $table) {
                DB::table($table)->delete();
            }
            // Six digits under a digest of APP_KEY, which whoever has the key can count through.
            DB::table('password_help_requests')->whereNull('used_at')->whereNull('stopped_at')->update(['stopped_at' => now()]);

            return ['sessions' => $sessions, 'connections' => $connections, 'invitations' => $invitations];
        }, attempts: 3);
    }
}
