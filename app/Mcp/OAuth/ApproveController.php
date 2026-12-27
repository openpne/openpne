<?php

declare(strict_types=1);

namespace App\Mcp\OAuth;

use App\Auth\Reauth\ReauthGrantRefused;
use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\SessionCredential;
use App\Features\AiAccount\Actions\BindConsentActor;
use App\Features\AiAccount\Actions\CreateAiAccount;
use App\Features\AiAccount\Calls\CallCredential;
use App\Features\AiAccount\Exceptions\AiAccountActionException;
use App\Http\Requests\OAuth\ConsentRequest;
use App\Mcp\McpAbilities;
use App\Models\AiCallDestination;
use App\Models\Member;
use App\Support\CapacityLock;
use App\Support\SecurityLog;
use App\Support\SnsSettingKey;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Bridge\Scope;
use Laravel\Passport\Bridge\User;
use Laravel\Passport\Http\Controllers\ConvertsPsrResponses;
use Laravel\Passport\Http\Controllers\HandlesOAuthErrors;
use League\OAuth2\Server\AuthorizationServer;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Passport's approve, with the subject and the scopes decided here rather than taken from the signed-in
 * user and the client's request (docs/internals/mcp.md, "Signing in from a client").
 */
class ApproveController
{
    use ConvertsPsrResponses, HandlesOAuthErrors;

    public function __construct(
        private readonly AuthorizationServer $server,
        private readonly BindConsentActor $bind,
        private readonly CreateAiAccount $create,
    ) {}

    public function consent(ConsentRequest $request, ResponseInterface $psrResponse): Response
    {
        $session = $request->session();
        $token = (string) $request->validated('auth_token');
        $id = (string) $request->validated('request');

        // Another tab's request is left in the session: only the screen that holds its token ends it.
        if (! is_string($session->get('authToken')) || ! hash_equals($session->get('authToken'), $token)) {
            return ConsentPage::unanswerable($request, $request->validated('request'));
        }

        /** @var Member $viewer */
        $viewer = $request->user();
        $actor = $request->actor();
        $readOnly = $request->boolean('read_only');
        // An AI account's messages are written to it, and are what it is there to answer; a person's are asked about.
        $messages = $actor !== 'self' || $request->boolean('messages');

        $settingsOnly = $request->boolean('settings_only');

        $approve = function () use ($request, $session, $psrResponse, $viewer, $actor, $readOnly, $messages, $settingsOnly, $token, $id): ?array {
            $locked = Member::whereKey($viewer->getKey())->lockForUpdate()->first();
            if ($locked === null || ! SessionCredential::stillHolds($session, $locked)) {
                throw new AuthenticationException;
            }

            $row = ConsentRequests::matching($session, $locked, $id, $token);
            if ($row === null || ! ConsentRequests::isOpen($row)) {
                return null;
            }

            ReauthGrants::claim($session, $locked, ReauthPurpose::OAuthConsent, $id, $request->reauthGrant());
            if (! ConsentRequests::end($row, 'approved')) {
                throw new ConsentRequestEnded;
            }

            $member = ($this->bind)($viewer, $actor === 'new' ? (int) ($this->create)($locked, (string) $request->validated('name'))->getKey() : $actor);
            $authRequest = ConsentRequests::sessionRequest($session) ?? throw new \LogicException('The row matched the session request.');
            $authRequest->setUser(new User((string) $member->getKey()));
            $authRequest->setScopes(array_map(
                fn (string $scope): Scope => new Scope($scope),
                [Registrar::OAUTH_SCOPE, ...($settingsOnly ? McpAbilities::settingsOnly() : McpAbilities::granted($readOnly, $messages))],
            ));
            $authRequest->setAuthorizationApproved(true);
            if ($settingsOnly) {
                // The earlier connection's tokens live on, longer than what it subscribed to: nothing else would end it.
                AiCallDestination::where('member_id', $member->getKey())
                    ->where('credential', CallCredential::ofClient($authRequest->getClient()->getIdentifier()))->delete();
            }

            return [
                $this->withErrorHandling(fn (): Response => $this->convertResponse(
                    $this->server->completeAuthorizationRequest($authRequest, $psrResponse)
                )),
                $member,
                $authRequest->getClient()->getIdentifier(),
            ];
        };

        try {
            // A new AI account takes the cap row before the transaction's first read, as CreateAiAccount does alone.
            $done = $actor === 'new'
                ? CapacityLock::hold(SnsSettingKey::AiAccountCapacity, fn (): ?array => $approve())
                : DB::transaction($approve);
        } catch (ConsentRequestEnded) {
            $done = null;
        } catch (ReauthGrantRefused) {
            throw $request->reauthAgain();
        } catch (AiAccountActionException $e) {
            return redirect()->route('mcp.oauth.consent.show', ['request' => $id])->withInput($request->choice())->with('error', $e->reason->message());
        } catch (AuthenticationException $e) {
            // The session no longer holds the person's row: end it here, not on the next request.
            Auth::guard('member')->logout();
            $session->invalidate();

            throw $e;
        }

        if ($done === null) {
            return ConsentPage::unanswerable($request, $id);
        }

        [$response, $member, $clientId] = $done;
        $session->forget(['authToken', 'authRequest']);

        SecurityLog::event('oauth.consent.approved', [
            'member_id' => (int) $viewer->getKey(),
            'actor_id' => (int) $member->getKey(),
            'client_id' => $clientId,
            'read_only' => ! $settingsOnly && $readOnly,
            'messages' => ! $settingsOnly && $messages,
            'settings_only' => $settingsOnly,
        ]);

        return $response;
    }
}
