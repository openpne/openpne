<?php

declare(strict_types=1);

namespace App\Features\AiAccount;

use App\Auth\Reauth\ReauthGrantRefused;
use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthMethods;
use App\Auth\Reauth\ReauthPurpose;
use App\Compat\RouteParityRegistry;
use App\Features\AiAccount\Actions\CreateAiAccount;
use App\Features\AiAccount\Actions\DeleteAiAccount;
use App\Features\AiAccount\Actions\IssueMcpToken;
use App\Features\AiAccount\Actions\RevokeMcpToken;
use App\Features\AiAccount\Actions\UpdateAiAccountIdentity;
use App\Features\AiAccount\Exceptions\AiAccountActionException;
use App\Features\AiAccount\Serializers\AiAccountSerializer;
use App\Features\AiAccount\Serializers\AiCallSerializer;
use App\Features\Group\Actions\CancelGroupJoinRequest;
use App\Features\Group\Actions\JoinGroup;
use App\Features\Group\Actions\QuitGroup;
use App\Features\Group\Exceptions\GroupActionException;
use App\Features\Group\Exceptions\GroupActionFailure;
use App\Features\Group\Queries\ListMemberGroups;
use App\Features\Group\Queries\SearchGroups;
use App\Features\Group\Serializers\GroupSerializer;
use App\Features\Member\Actions\RemoveAvatar;
use App\Features\Member\Actions\SetAvatar;
use App\Features\Member\MemberConfigCategory;
use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Notifications\ConsumeNotificationRows;
use App\Features\Notifications\NotificationTarget;
use App\Files\ImageProcessingException;
use App\Files\ImageProcessorUnavailableException;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Http\Requests\AiAccount\CreateAiAccountRequest;
use App\Http\Requests\AiAccount\DeleteAiAccountRequest;
use App\Http\Requests\AiAccount\IssueAiTokenRequest;
use App\Http\Requests\AiAccount\UpdateAiAccountRequest;
use App\Http\Requests\Member\AvatarRequest;
use App\Mcp\McpAbilities;
use App\Models\Group;
use App\Models\Member;
use App\Support\Feature;
use App\Support\RequestRepeatLimit;
use App\Support\SecurityLog;
use App\Support\SurfaceResolver;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only creation asks the site setting: everything else here answers to ownership alone, so switching
 * AI accounts off closes the door without stranding what is behind it.
 */
class AiAccountController extends Controller
{
    use RespondsWithSurface;

    public function __construct(private readonly AiAccountSettings $settings) {}

    /**
     * Classic keeps the same list on the member-config category page.
     */
    public function index(Request $request, ConsumeNotificationRows $feedRows): InertiaResponse|RedirectResponse
    {
        if (SurfaceResolver::resolve($request, 'member') === SurfaceResolver::CLASSIC) {
            $request->session()->reflash();

            return $this->listRedirect($request);
        }

        $viewer = $this->viewer();
        $feedRows->markTargetsRead((int) $viewer->getKey(), NotificationTarget::aiAccounts());

        return Inertia::render('member/config/ai/index', AiAccountSerializer::list($viewer, $this->settings));
    }

    /**
     * Dual-surface unlike the other config detail pages: this is the only way to give an account's
     * group seats up.
     */
    public function show(
        Request $request,
        Member $member,
        ListMemberGroups $joinedGroups,
        SearchGroups $searchGroups,
        SelfIntroductionField $selfIntroductionField,
    ): View|InertiaResponse {
        Gate::authorize('manageAiAccount', $member);

        $page = $this->pageData($request, $member, $joinedGroups, $searchGroups, $selfIntroductionField);

        return $this->respondWith($request, 'member', [
            SurfaceResolver::CLASSIC => fn () => $this->classicPage($request, $member, $page),
            SurfaceResolver::MODERN => function () use ($member, $page) {
                $props = [
                    'account' => MemberRefSerializer::ref($member),
                    'selfIntroduction' => $page['selfIntroduction'],
                    'tokens' => $page['tokens'],
                    'reauth' => ReauthMethods::of($this->viewer()),
                    'calls' => AiCallSerializer::panel($member),
                ];

                if ($page['groupsOn']) {
                    $props['groups'] = [
                        'joined' => array_map([GroupSerializer::class, 'summary'], $page['joined']->all()),
                        'pending' => array_map([GroupSerializer::class, 'summary'], $page['pending']->all()),
                        // Every group, not only the joinable ones, so the pager keeps telling the
                        // truth about how big the catalogue is.
                        'browse' => GroupSerializer::detailPaginator($page['browse']),
                        'joinedIds' => $page['joined']->modelKeys(),
                        'pendingIds' => $page['pending']->modelKeys(),
                        'keyword' => $page['keyword'],
                    ];
                }

                return Inertia::render('member/config/ai/show', $props);
            },
        ]);
    }

    /**
     * @return array{keyword: string, groupsOn: bool, joined: EloquentCollection<int, Group>, pending: EloquentCollection<int, Group>, browse: mixed, tokens: array<string, mixed>, selfIntroduction: array<string, mixed>|null}
     */
    private function pageData(Request $request, Member $member, ListMemberGroups $joinedGroups, SearchGroups $searchGroups, SelfIntroductionField $selfIntroductionField): array
    {
        // Not a cast: `?keyword[]=` hands us an array, and casting one is a fatal, not a search.
        $raw = $request->query('keyword');
        $keyword = is_string($raw) ? $raw : '';
        // The POSTs behind these panels have their own gate; hiding them is not the check.
        $groupsOn = Feature::Group->enabled();
        /** @var EloquentCollection<int, Group> $joined */
        $joined = $groupsOn ? $joinedGroups->all($member) : new EloquentCollection;
        /** @var EloquentCollection<int, Group> $pending */
        $pending = $groupsOn
            ? $member->groupJoinRequests()->with(['category', 'image'])->withCount('members')->orderByDesc('groups.created_at')->orderByDesc('groups.id')->get()
            : new EloquentCollection;
        // OpenPNE 3's Doctrine I18n lang code.
        $lang = app()->getLocale() === 'ja' ? 'ja_JP' : 'en';

        return [
            'keyword' => $keyword,
            'groupsOn' => $groupsOn,
            'joined' => $joined,
            'pending' => $pending,
            // Named, so a page the token POST draws does not page through the POST's address.
            'browse' => $groupsOn ? $searchGroups($keyword)->withPath(route('member.config.ai.show', ['member' => $member->getKey()])) : null,
            'tokens' => AiAccountSerializer::tokens($member),
            'selfIntroduction' => AiAccountSerializer::selfIntroduction($member, $selfIntroductionField(), $lang),
        ];
    }

    /**
     * @param  array{keyword: string, groupsOn: bool, joined: EloquentCollection<int, Group>, pending: EloquentCollection<int, Group>, browse: mixed, tokens: array<string, mixed>, selfIntroduction: array<string, mixed>|null}  $page
     */
    private function classicPage(Request $request, Member $member, array $page, ?string $newToken = null): View
    {
        return view('member.ai-account', [
            'aiAccount' => $member,
            'selfIntroduction' => $page['selfIntroduction'],
            'tokens' => $page['tokens'],
            'newToken' => $newToken,
            'tokenGrant' => ReauthGrants::pending($request->session(), $this->viewer(), ReauthPurpose::AiToken, (string) $member->getKey()),
            'groupsOn' => $page['groupsOn'],
            'joined' => $page['joined'],
            'pending' => $page['pending'],
            'browse' => $page['browse'],
            'keyword' => $page['keyword'],
            'joinedIds' => $page['joined']->modelKeys(),
            'pendingIds' => $page['pending']->modelKeys(),
            // Named, not read off the current route, which is the token POST's when this answers one.
            'layout' => RouteParityRegistry::layout('member.config.ai.show'),
        ]);
    }

    public function store(CreateAiAccountRequest $request, CreateAiAccount $create): RedirectResponse
    {
        try {
            $aiAccount = $create($this->viewer(), (string) $request->validated('name'));
        } catch (AiAccountActionException $e) {
            return $this->listRedirect($request)->with('error', $e->reason->message());
        }

        return $this->accountRedirect($aiAccount)->with('status', __('AI account created.'));
    }

    /**
     * No password, unlike the token pair and the delete below: this is the same edit a person makes
     * to their own name and bio.
     */
    public function update(UpdateAiAccountRequest $request, Member $member, UpdateAiAccountIdentity $update): RedirectResponse
    {
        Gate::authorize('manageAiAccount', $member);

        $update($member, (string) $request->validated('name'), $request->validated('self_introduction'));

        return $this->accountRedirect($member)->with('status', __('AI account updated.'));
    }

    public function updateAvatar(AvatarRequest $request, Member $member, SetAvatar $action): RedirectResponse
    {
        Gate::authorize('manageAiAccount', $member);

        try {
            $action($member, $request->file('image'));
        } catch (ImageProcessingException|ImageProcessorUnavailableException $e) {
            // SetAvatar uses FileUploader directly, so the refused picture arrives raw and is
            // turned into a field error here.
            throw ValidationException::withMessages(['image' => [$e::userMessage()]]);
        }

        return $this->accountRedirect($member)->with('status', __('Profile image updated.'));
    }

    public function destroyAvatar(Member $member, RemoveAvatar $action): RedirectResponse
    {
        Gate::authorize('manageAiAccount', $member);

        $action($member);

        return $this->accountRedirect($member)->with('status', __('Profile image removed.'));
    }

    public function destroy(DeleteAiAccountRequest $request, Member $member, DeleteAiAccount $delete): RedirectResponse
    {
        Gate::authorize('manageAiAccount', $member);

        $delete($this->viewer(), $member, $request->reauthProof(), $request->session());

        return $this->listRedirect($request)->with('status', __('AI account deleted.'));
    }

    /**
     * The raw token goes out in this answer, never through the session (docs/internals/security.md,
     * "AI account access tokens"); a script's answer carries its message too, since a flash can be
     * spent by another request before the page reads it.
     */
    public function storeToken(
        IssueAiTokenRequest $request,
        Member $member,
        IssueMcpToken $issue,
        ListMemberGroups $joinedGroups,
        SearchGroups $searchGroups,
        SelfIntroductionField $selfIntroductionField,
    ): Response {
        Gate::authorize('manageAiAccount', $member);
        // Only a page older than the one that asks for JSON posts through Inertia, and it could not show the token.
        if ($request->hasHeader('X-Inertia')) {
            return Inertia::location(route('member.config.ai.show', ['member' => $member->getKey()]));
        }

        try {
            $token = $issue($member, $request->boolean('read_only'), $request->session(), $request->reauthGrant(), settingsOnly: $request->boolean('settings_only'));
        } catch (ReauthGrantRefused $e) {
            if (! ReauthGrants::wasUsed($request->session(), $this->viewer(), ReauthPurpose::AiToken, (string) $member->getKey(), $e->grantId)) {
                throw $request->reauthAgain();
            }

            return $this->tokenRefused($request, $member, 'status', __('A token was already issued with this identity check. If it was not shown to you, revoke it and issue a new one.'));
        } catch (AiAccountActionException $e) {
            return $this->tokenRefused($request, $member, 'error', $e->reason->message());
        } catch (AuthenticationException $e) {
            // The session's password is not the owner's any more: end it here, not on the next request.
            Auth::guard('member')->logout();
            $request->session()->invalidate();

            throw $e;
        }

        // After the Action's commit, so a rolled-back mint is never recorded as one; `via` is what
        // separates this line from the CLI's, so the audit line stays the caller's to write.
        SecurityLog::event('token.issued', [
            'member_id' => (int) $member->getKey(),
            'owner_id' => $this->viewer()->getKey(),
            'name' => McpAbilities::TOKEN_NAME,
            'abilities' => implode(' ', $token->accessToken->abilities),
            'via' => 'owner',
        ]);

        if ($request->expectsJson()) {
            return response()->json(['token' => $token->plainTextToken, 'status' => __('Access token issued.')], 201);
        }

        $request->session()->now('status', __('Access token issued.'));
        $page = $this->pageData($request, $member, $joinedGroups, $searchGroups, $selfIntroductionField);

        return response($this->classicPage($request, $member, $page, $token->plainTextToken));
    }

    private function tokenRefused(Request $request, Member $member, string $key, string $message): Response
    {
        if ($request->expectsJson()) {
            return response()->json([$key => $message], 409);
        }

        return $this->accountRedirect($member)->with($key, $message);
    }

    public function destroyToken(Member $member, int $token, RevokeMcpToken $revoke): RedirectResponse
    {
        Gate::authorize('manageAiAccount', $member);

        abort_unless($revoke($member, $token), 404);

        SecurityLog::event('token.revoked', [
            'member_id' => (int) $member->getKey(),
            'owner_id' => $this->viewer()->getKey(),
            'name' => McpAbilities::TOKEN_NAME,
            'count' => 1,
            'via' => 'owner',
        ]);

        return $this->accountRedirect($member)->with('status', __('Access token revoked.'));
    }

    public function joinGroup(Request $request, Member $member, Group $group, JoinGroup $join): RedirectResponse
    {
        return $this->groupAction($request, $member, fn () => $join($member, $group), fn (bool $requested) => $requested
            ? __('Join request sent for this AI account.')
            : __('This AI account has joined the %community%.'));
    }

    public function quitGroup(Request $request, Member $member, Group $group, QuitGroup $quit): RedirectResponse
    {
        return $this->groupAction($request, $member, fn () => $quit($member, $group), __('This AI account has left the %community%.'));
    }

    public function cancelGroupRequest(Request $request, Member $member, Group $group, CancelGroupJoinRequest $cancel): RedirectResponse
    {
        return $this->groupAction($request, $member, fn () => $cancel($member, $group), __('Join request cancelled.'));
    }

    /** @param  string|Closure(mixed): string  $status  given the action's result when a closure */
    private function groupAction(Request $request, Member $member, callable $action, string|Closure $status): RedirectResponse
    {
        Gate::authorize('manageAiAccount', $member);

        $back = $this->accountRedirect($member);

        try {
            $result = $action();
        } catch (GroupActionException $e) {
            return $back->with('error', $this->groupMessageFor($e->reason, $e->retryAfter));
        }

        return $back->with('status', $status instanceof Closure ? $status($result) : $status);
    }

    private function accountRedirect(Member $member): RedirectResponse
    {
        return redirect()->route('member.config.ai.show', ['member' => $member->getKey()]);
    }

    private function listRedirect(Request $request): RedirectResponse
    {
        return SurfaceResolver::resolve($request, 'member') === SurfaceResolver::CLASSIC
            ? redirect()->route('member.config', ['category' => MemberConfigCategory::Ai->value])
            : redirect()->route('member.config.ai');
    }

    private function groupMessageFor(GroupActionFailure $reason, int $retryAfter = 0): string
    {
        return match ($reason) {
            GroupActionFailure::AlreadyMember => __('This AI account is already in that %community%.'),
            // Reachable without a visible pending panel: a policy flipped to Anyone-can-join leaves
            // the old request standing, and joining is refused until it is cancelled.
            GroupActionFailure::AlreadyRequested => __('This AI account has already applied to that %community%. Cancel the request first.'),
            GroupActionFailure::NotMember => __('This AI account is not in that %community%.'),
            GroupActionFailure::NotPending => __('No pending request found.'),
            GroupActionFailure::AdminCannotQuit => __('This AI account administers that %community%. Transfer the role before leaving.'),
            GroupActionFailure::TooManyRequests => __('This AI account can send this %community% up to :max join requests in 24 hours. It can send one again after :time.', ['max' => RequestRepeatLimit::max(), 'time' => RequestRepeatLimit::retryTime($retryAfter)]),
            default => __('That could not be done.'),
        };
    }
}
