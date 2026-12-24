<?php

declare(strict_types=1);

namespace App\Mcp\OAuth;

use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\Reauth\ReauthPurpose;
use App\Models\Member;
use App\Models\OAuthConsentRequest;
use App\Models\ReauthGrant;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Bridge\Client;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Bridge\User;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;

/** See docs/internals/mcp.md, "Signing in from a client". */
final class ConsentRequests
{
    public const SECONDS = 600;

    /**
     * Called where Passport has just put a new `authToken` and `authRequest` in the session. Null when the
     * login no longer holds; the login's earlier live rows are deleted, since Passport's slot has moved on.
     */
    public static function open(Session $session, Member $member): ?OAuthConsentRequest
    {
        $identifier = ReauthLogin::identifier($session);
        $authRequest = self::sessionRequest($session);
        $token = $session->get('authToken');
        if ($authRequest === null || ! is_string($token)) {
            throw new \LogicException('A consent request is opened right after Passport stored the authorization request.');
        }

        return DB::transaction(function () use ($session, $member, $identifier, $authRequest, $token): ?OAuthConsentRequest {
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->first();
            if ($identifier === null || $locked === null || ! ReauthLogin::holds($session, $locked)) {
                return null;
            }

            $login = ReauthLogin::digest($identifier);
            $now = now()->getTimestamp();
            // Read first and deleted by key, as ReauthGrants::issue revokes; a lapsed row is left to the prune, which matching() refuses once a later one exists.
            $replaced = OAuthConsentRequest::where('member_id', $locked->getKey())->where('login_key', $login)
                ->whereNull('ended_at')->where('expires_at', '>', $now)->pluck('id')->all();
            if ($replaced !== []) {
                OAuthConsentRequest::whereKey($replaced)->whereNull('ended_at')->delete();
            }

            return OAuthConsentRequest::create([
                'id' => bin2hex(random_bytes(20)),
                'member_id' => $locked->getKey(),
                'login_key' => $login,
                'digest' => self::digest($authRequest),
                'token_digest' => ReauthGrants::digest('consent-token', $token),
                'expires_at' => $now + self::SECONDS,
            ]);
        });
    }

    /**
     * The row the screen named, ended or not, when the carried token is the session's, both still belong to
     * it, and no later authorize of the login replaced it. The row is read FOR UPDATE, so only a call under the member's lock decides.
     */
    public static function matching(Session $session, Member $member, mixed $id, mixed $token): ?OAuthConsentRequest
    {
        $current = $session->get('authToken');
        $identifier = ReauthLogin::identifier($session);
        $authRequest = self::sessionRequest($session);
        if (! is_string($id) || ! is_string($token) || ! is_string($current) || $token === '' || ! hash_equals($current, $token)
            || $identifier === null || $authRequest === null) {
            return null;
        }

        $row = OAuthConsentRequest::whereKey($id)->where('member_id', $member->getKey())->lockForUpdate()->first();

        return $row !== null
            && hash_equals($row->login_key, ReauthLogin::digest($identifier))
            && hash_equals($row->token_digest, ReauthGrants::digest('consent-token', $token))
            && hash_equals($row->digest, self::digest($authRequest))
            && ! OAuthConsentRequest::where('member_id', $row->member_id)->where('login_key', $row->login_key)
                ->where('expires_at', '>', $row->expires_at)->exists()
            ? $row : null;
    }

    /** Whether the request named was followed by one the session holds now, live and not yet answered. */
    public static function replaced(Session $session, Member $member, mixed $id): bool
    {
        $token = $session->get('authToken');
        if (! is_string($token) || ! is_string($id)) {
            return false;
        }

        return OAuthConsentRequest::where('member_id', $member->getKey())
            ->where('token_digest', ReauthGrants::digest('consent-token', $token))
            ->whereNull('ended_at')->where('expires_at', '>', now()->getTimestamp())
            ->whereKeyNot($id)
            ->exists();
    }

    public static function isOpen(OAuthConsentRequest $row): bool
    {
        return $row->ended_at === null && $row->expires_at > now()->getTimestamp();
    }

    /**
     * True for the one request that ended it. Under the member's lock; a deny ends a lapsed request too
     * and revokes the grants still open for it.
     *
     * @param  'approved'|'denied'  $outcome
     */
    public static function end(OAuthConsentRequest $row, string $outcome): bool
    {
        $now = now()->getTimestamp();
        $ended = OAuthConsentRequest::whereKey($row->id)->whereNull('ended_at')
            ->when($outcome === 'approved', fn ($query) => $query->where('expires_at', '>', $now))
            ->update(['ended_at' => $now, 'outcome' => $outcome]) === 1;

        if ($ended && $outcome === 'denied') {
            // Read first and updated by key, as ReauthGrants::issue does, so no UPDATE holds an index gap.
            $open = ReauthGrant::where('member_id', $row->member_id)->where('purpose', ReauthPurpose::OAuthConsent->value)
                ->where('subject', ReauthGrants::digest('subject', $row->id))->whereNull('used_at')->whereNull('revoked_at')
                ->where('expires_at', '>', $now)->pluck('id')->all();
            if ($open !== []) {
                ReauthGrant::whereKey($open)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => $now]);
            }
        }

        return $ended;
    }

    /** Passport's stored request, read back only as the classes it is made of. */
    public static function sessionRequest(Session $session): ?AuthorizationRequest
    {
        $serialized = $session->get('authRequest');
        if (! is_string($serialized)) {
            return null;
        }

        $request = unserialize($serialized, ['allowed_classes' => [AuthorizationRequest::class, Client::class, Scope::class, User::class]]);

        return $request instanceof AuthorizationRequest ? $request : null;
    }

    /** The redirect URI the code goes to: league's own choice when the client left it out. */
    public static function redirectUri(AuthorizationRequest $request): string
    {
        $registered = $request->getClient()->getRedirectUri();

        return $request->getRedirectUri() ?? (is_array($registered) ? (string) ($registered[0] ?? '') : $registered);
    }

    private static function digest(AuthorizationRequest $request): string
    {
        return ReauthGrants::digest('consent-request', (string) json_encode([
            $request->getClient()->getIdentifier(),
            self::redirectUri($request),
            array_map(fn ($scope): string => $scope->getIdentifier(), $request->getScopes()),
            $request->getState(),
            $request->getGrantTypeId(),
            $request->getCodeChallenge(),
            $request->getCodeChallengeMethod(),
        ]));
    }
}
