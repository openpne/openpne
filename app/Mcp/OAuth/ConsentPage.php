<?php

declare(strict_types=1);

namespace App\Mcp\OAuth;

use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthLogin;
use App\Auth\Reauth\ReauthMethods;
use App\Auth\Reauth\ReauthPurpose;
use App\Features\AiAccount\AiAccountSettings;
use App\Features\AiProposals\ProposalLeave;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Models\Member;
use App\Models\OAuthConsentRequest;
use App\Support\Feature;
use App\Support\SurfaceResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The screen names the host the code will be sent to, which league has already matched against the
 * client's registration; the client's own name is a label the registrant chose.
 */
final class ConsentPage
{
    public function __construct(private readonly AiAccountSettings $settings) {}

    /**
     * Passport's view, drawn by every authorize request, each of which opens a new consent request.
     *
     * @param  array{user: Member, request: Request, authToken: string}  $params
     */
    public function render(array $params): Response
    {
        $request = $params['request'];
        $row = ConsentRequests::open($request->session(), $params['user']);
        if ($row === null) {
            // A login that no longer holds, or one from before grants that names none, signs in again and comes back here.
            $response = ReauthLogin::relogin($request);
            // After relogin invalidated the session, which would have dropped it.
            $request->session()->put('url.intended', $request->fullUrl());

            return $response;
        }

        return $this->draw($request, $params['user'], $row, $params['authToken']);
    }

    /** The same request drawn again, where a check or a refused choice returns to. */
    public function show(Request $request, string $consentRequest): Response
    {
        /** @var Member $viewer */
        $viewer = $request->user();
        $session = $request->session();
        $token = $session->get('authToken');
        $row = DB::transaction(function () use ($session, $viewer, $consentRequest, $token): OAuthConsentRequest|false|null {
            $locked = Member::whereKey($viewer->getKey())->lockForUpdate()->firstOrFail();
            if (! ReauthLogin::holds($session, $locked)) {
                return false;
            }
            $row = ConsentRequests::matching($session, $locked, $consentRequest, $token);

            return $row !== null && ConsentRequests::isOpen($row) ? $row : null;
        });

        return match (true) {
            $row === false => ReauthLogin::relogin($request),
            $row !== null && is_string($token) => $this->draw($request, $viewer, $row, $token),
            default => self::unanswerable($request, $consentRequest),
        };
    }

    /**
     * The page for a request that can no longer be answered. Where another tab's newer request took its place,
     * starting again from the app would replace that one too, so the reader is sent to that tab instead.
     */
    public static function unanswerable(Request $request, mixed $consentRequest): Response
    {
        /** @var Member $viewer */
        $viewer = $request->user();

        return self::ended($request, ConsentRequests::replaced($request->session(), $viewer, $consentRequest)
            ? __('A newer connection request is open. Please continue there, or start again from the app.')
            : __('This connection request has expired. Please start again from the app.'));
    }

    public static function ended(Request $request, string $message): Response
    {
        $response = SurfaceResolver::resolve($request, 'mcp') === SurfaceResolver::CLASSIC
            ? response()->view('auth.oauth-ended', ['message' => $message])
            : Inertia::render('auth/oauth-ended', ['message' => $message])->toResponse($request);

        return $response->setStatusCode(410);
    }

    private function draw(Request $request, Member $viewer, OAuthConsentRequest $row, string $token): Response
    {
        $authRequest = ConsentRequests::sessionRequest($request->session()) ?? throw new \LogicException('The row matched the session request.');
        $accounts = $viewer->aiAccounts()->with('avatar.file')->orderBy('id')->get();
        $grant = ReauthGrants::pending($request->session(), $viewer, ReauthPurpose::OAuthConsent, $row->id);

        $props = [
            'client' => [
                'name' => $authRequest->getClient()->getName(),
                'host' => (string) parse_url(ConsentRequests::redirectUri($authRequest), PHP_URL_HOST),
            ],
            'actors' => [
                'aiAccounts' => $accounts->map(MemberRefSerializer::ref(...))->all(),
                'canCreate' => $this->settings->canCreate($accounts->count()),
            ],
            'authToken' => $token,
            'consentRequest' => $row->id,
            'grant' => $grant === null ? null : ['id' => $grant->id, 'expiresIn' => $grant->expires_at - now()->getTimestamp()],
            'reauth' => ReauthMethods::of($viewer),
            'choice' => [
                'actor' => is_string($actor = $request->old('actor')) ? $actor : null,
                'name' => is_string($name = $request->old('name')) ? $name : '',
                'readOnly' => $request->old('read_only') === '1',
                'messages' => $request->old('messages') === '1',
                'settingsOnly' => $request->old('settings_only') === '1',
            ],
            // An offer, not a gate: anyone may connect an AI for less than it could have.
            'offersSettingsOnly' => $viewer->isAdministrator() || $accounts->contains(static fn (Member $account): bool => $account->mayPropose(ProposalLeave::Settings)),
            'offersMessages' => Feature::DirectMessage->enabled(),
            // A plain form, not an Inertia visit: the approval answers with a redirect to the client,
            // which an XHR could not follow.
            'csrfToken' => csrf_token(),
        ];

        if (SurfaceResolver::resolve($request, 'mcp') === SurfaceResolver::CLASSIC) {
            return response()->view('auth.oauth-authorize', $props);
        }

        return Inertia::render('auth/oauth-authorize', $props)->toResponse($request);
    }
}
