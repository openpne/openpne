<?php

namespace App\Features\Friend;

use App\Features\Block\BlockLookup;
use App\Features\Friend\Actions\AcceptFriendRequest;
use App\Features\Friend\Actions\CancelFriendRequest;
use App\Features\Friend\Actions\RejectFriendRequest;
use App\Features\Friend\Actions\SendFriendRequest;
use App\Features\Friend\Actions\Unfriend;
use App\Features\Friend\Exceptions\FriendActionException;
use App\Features\Friend\Exceptions\FriendActionFailure;
use App\Features\Friend\Queries\ListFriends;
use App\Features\Friend\Queries\ListPendingRequests;
use App\Features\Friend\Queries\PendingRequestDirection;
use App\Features\Friend\Serializers\FriendSerializer;
use App\Features\Notifications\ConsumeNotificationRows;
use App\Features\Notifications\NotificationTarget;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Friend\AcceptRequest;
use App\Http\Requests\Friend\LinkRequest;
use App\Http\Requests\Friend\RejectRequest;
use App\Models\Member;
use App\Support\RequestNote;
use App\Support\SurfaceResolver;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

class FriendController extends Controller
{
    use RespondsWithSurface;

    private const SURFACE_CLASSIC = 'classic';

    private const SURFACE_MODERN = 'modern';

    public function list(Request $request, ListFriends $query): View|InertiaResponse
    {
        $viewer = $this->viewer();
        $owner = $this->memberSubject($request->has('id')
            ? Member::findOrFail((int) $request->query('id'))
            : null);
        $friends = $query($viewer, $owner);

        return $this->respondWith($request, 'friend', [
            self::SURFACE_CLASSIC => fn () => view('friend.list', [
                'owner' => $owner,
                'friends' => $friends,
            ]),
            self::SURFACE_MODERN => fn () => Inertia::render('friend/list', [
                'owner' => FriendSerializer::member($owner),
                'isOwner' => $viewer->is($owner),
                'friends' => FriendSerializer::paginator($friends),
            ]),
        ]);
    }

    /** Classic-only: Modern folded OpenPNE 3's `friend/manage` roster into `friend/list`. */
    public function manage(Request $request, ListFriends $query): View|RedirectResponse
    {
        if (SurfaceResolver::resolve($request, 'friend') === SurfaceResolver::MODERN) {
            return redirect()->route('friend.list');
        }

        $viewer = $this->viewer();

        return $this->classicPage('friend.manage', [
            'friends' => $query($viewer, $viewer),
        ]);
    }

    public function requests(Request $request, ListPendingRequests $query, ConsumeNotificationRows $feedRows): View|InertiaResponse
    {
        $viewer = $this->viewer();
        $received = $query($viewer, PendingRequestDirection::Received, pageName: 'received_page');
        $sent = $query($viewer, PendingRequestDirection::Sent, pageName: 'sent_page');
        $feedRows->markTargetsRead((int) $viewer->getKey(), NotificationTarget::friendRequests());

        return $this->respondWith($request, 'friend', [
            self::SURFACE_CLASSIC => fn () => view('friend.requests', [
                'received' => $received,
                'sent' => $sent,
            ]),
            self::SURFACE_MODERN => fn () => Inertia::render('friend/requests', [
                'received' => FriendSerializer::receivedPaginator($received),
                'sent' => FriendSerializer::paginator($sent),
            ]),
        ]);
    }

    public function showLink(Request $request): View|InertiaResponse|RedirectResponse
    {
        return $this->linkScreen($request, Member::findOrFail((int) $request->query('id')));
    }

    private function linkScreen(Request $request, Member $target): View|InertiaResponse|RedirectResponse
    {
        $viewer = $this->viewer();

        if ($viewer->is($target) || BlockLookup::hasAnyBlockBetween($viewer, $target)) {
            abort(404);
        }
        $this->markLocalNavSubject($target); // the target's friend localNav
        if ($viewer->isFriendsWith($target)) {
            return $this->leaveLinkScreen($request, $target, 'friend.list', error: $this->messageFor(FriendActionFailure::AlreadyFriends));
        }
        if ($target->hasPendingRequestFrom($viewer)) {
            return $this->leaveLinkScreen($request, $target, 'friend.requests', error: $this->messageFor(FriendActionFailure::DuplicateRequest));
        }
        if ($target->isAiAccount()) {
            return redirect()->route('member.profile.show', $target)
                ->with('error', $this->messageFor(FriendActionFailure::AiAccount));
        }

        return $this->respondWith($request, 'friend', [
            self::SURFACE_CLASSIC => fn () => view('friend.link', [
                'target' => $target,
            ]),
            self::SURFACE_MODERN => fn () => Inertia::render('friend/link', [
                'target' => FriendSerializer::member($target),
            ]),
        ]);
    }

    public function submitLink(LinkRequest $request, SendFriendRequest $action): Response
    {
        $target = $request->target();
        $again = RequestNote::again($request, 'friend', route('friend.link.show', ['id' => $target->getKey()]), 'friend.link.show', fn () => $this->linkScreen($request, $target));
        $note = RequestNote::from($request, 'friend_link', $again);

        try {
            $friends = $action($this->viewer(), $target, $note);
        } catch (FriendActionException $e) {
            $error = $this->messageFor($e->reason, $e->retryAfter);

            return match ($e->reason) {
                FriendActionFailure::TooManyRequests => RequestNote::refused($request, 'friend_link', $again, $error),
                // A blocked viewer gets a 404 on the target's profile.
                FriendActionFailure::Blocked, FriendActionFailure::SelfFriendship => $this->redirectAfterSubmit('friend.list', error: $error),
                default => $this->leaveLinkScreen($request, $target, 'friend.list', error: $error),
            };
        }

        return $this->leaveLinkScreen($request, $target, 'friend.list', status: $friends ? __('%Friend% request accepted.') : __('%Friend% request sent.'));
    }

    /** Classic goes to the target's profile with a notice, as OpenPNE 3's executeLink did; Modern to its own screen. */
    private function leaveLinkScreen(Request $request, Member $target, string $modernRoute, ?string $status = null, ?string $error = null): RedirectResponse
    {
        if (SurfaceResolver::resolve($request, 'friend') === SurfaceResolver::MODERN) {
            return $this->redirectAfterSubmit($modernRoute, status: $status, error: $error);
        }

        return redirect()->route('member.profile.show', $target)
            ->with(array_filter(['status' => $status, 'error' => $error]));
    }

    public function submitAccept(AcceptRequest $request, AcceptFriendRequest $action): RedirectResponse
    {
        try {
            $action($this->viewer(), $request->requester());
        } catch (FriendActionException $e) {
            return $this->redirectAfterSubmit('friend.requests', error: $this->messageFor($e->reason));
        }

        return $this->redirectAfterSubmit('friend.list', status: __('%Friend% request accepted.'));
    }

    public function submitReject(RejectRequest $request, RejectFriendRequest $action): RedirectResponse
    {
        try {
            $action($this->viewer(), $request->requester());
        } catch (FriendActionException $e) {
            return $this->redirectAfterSubmit('friend.requests', error: $this->messageFor($e->reason));
        }

        return $this->redirectAfterSubmit('friend.requests', status: __('%Friend% request rejected.'));
    }

    public function submitCancel(LinkRequest $request, CancelFriendRequest $action): RedirectResponse
    {
        try {
            $action($this->viewer(), $request->target());
        } catch (FriendActionException $e) {
            return $this->redirectAfterSubmit('friend.requests', error: $this->messageFor($e->reason));
        }

        return $this->redirectAfterSubmit('friend.requests', status: __('%Friend% request cancelled.'));
    }

    public function showUnlink(Request $request, string $member): View|RedirectResponse
    {
        $target = $this->unlinkTarget($request, (int) $member);
        if ($target instanceof RedirectResponse) {
            return $target;
        }

        // Modern has no confirm screen; it confirms on the profile.
        if (SurfaceResolver::resolve($request, 'friend') === SurfaceResolver::MODERN) {
            return redirect()->route('member.profile.show', $target);
        }

        $this->markLocalNavSubject($target); // the target's friend localNav

        return $this->classicPage('friend.unlink', ['target' => $target]);
    }

    public function submitUnlink(Request $request, string $member, Unfriend $action): RedirectResponse
    {
        $target = $this->unlinkTarget($request, (int) $member);
        if ($target instanceof RedirectResponse) {
            return $target;
        }

        try {
            $action($this->viewer(), $target);
        } catch (FriendActionException $e) {
            return $this->redirectAfterSubmit($this->unlinkReturnRoute($request), error: $this->messageFor($e->reason));
        }

        return $this->redirectAfterSubmit($this->unlinkReturnRoute($request), status: __('%Friend% removed.'));
    }

    /**
     * OpenPNE 3's executeUnlink gate: a missing or self id goes home, an absent or non-%friend%
     * member to the roster with a notice; nothing here 404s.
     */
    private function unlinkTarget(Request $request, int $id): Member|RedirectResponse
    {
        $viewer = $this->viewer();
        if ($id === 0 || $viewer->getKey() === $id) {
            return redirect()->route('home');
        }

        $target = Member::find($id);
        if ($target === null || ! $viewer->isFriendsWith($target)) {
            return redirect()->route($this->unlinkReturnRoute($request))
                ->with('error', $this->messageFor(FriendActionFailure::NotFriends));
        }

        return $target;
    }

    private function unlinkReturnRoute(Request $request): string
    {
        return SurfaceResolver::resolve($request, 'friend') === SurfaceResolver::MODERN
            ? 'friend.list'
            : 'friend.manage';
    }

    private function messageFor(FriendActionFailure $reason, int $retryAfter = 0): string
    {
        return FriendActionMessage::for($reason, $retryAfter);
    }
}
