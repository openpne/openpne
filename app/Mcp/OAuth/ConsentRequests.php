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
use Laravel\Passport\Bridge\Client;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Bridge\User;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;

/** See docs/internals/mcp.md, "Signing in from a client". */
final class ConsentRequests
{
    public const SECONDS = 600;

    /** Called where Passport has just put a new `authToken` and `authRequest` in the session; the caller made sure the login carries an identifier. */
    public static function open(Session $session, Member $member): OAuthConsentRequest
    {
        $identifier = ReauthLogin::identifier($session);
        $authRequest = self::sessionRequest($session);
        $token = $session->get('authToken');
        if ($identifier === null || $authRequest === null || ! is_string($token)) {
            throw new \LogicException('A consent request is opened only for a login with an identifier, right after Passport stored the authorization request.');
        }

        return OAuthConsentRequest::create([
            'id' => bin2hex(random_bytes(20)),
            'member_id' => $member->getKey(),
            'login_key' => ReauthLogin::digest($identifier),
            'digest' => self::digest($authRequest),
            'token_digest' => ReauthGrants::digest('consent-token', $token),
            'expires_at' => now()->getTimestamp() + self::SECONDS,
        ]);
    }

    /**
     * The row the screen named, when the carried token is the session's and both still belong to that row,
     * ended or not. Read under the member's lock where the answer decides a write.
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

        $row = OAuthConsentRequest::whereKey($id)->where('member_id', $member->getKey())->first();

        return $row !== null
            && hash_equals($row->login_key, ReauthLogin::digest($identifier))
            && hash_equals($row->token_digest, ReauthGrants::digest('consent-token', $token))
            && hash_equals($row->digest, self::digest($authRequest))
            ? $row : null;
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
                ->where('subject', ReauthGrants::digest('subject', $row->id))->whereNull('used_at')->whereNull('revoked_at')->pluck('id')->all();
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
