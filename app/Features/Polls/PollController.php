<?php

declare(strict_types=1);

namespace App\Features\Polls;

use App\Features\Polls\Actions\CastVote;
use App\Features\Polls\Actions\ChangePoll;
use App\Features\Polls\Exceptions\PollRefused;
use App\Features\Polls\Queries\PollReader;
use App\Features\Polls\Queries\PollTallies;
use App\Features\Polls\Queries\PollVoters;
use App\Features\Polls\Serializers\PollSerializer;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Models\Poll;
use App\Support\GuestLoginRedirect;
use App\Support\SameOriginReferer;
use App\Support\SurfaceResolver;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** JSON where it is asked for, and otherwise back to the page a Classic form was pressed on. Every refusal is a 404. */
class PollController extends Controller
{
    use RespondsWithSurface;

    /**
     * Where the poll stands: the address its link carries, which no post's own address could be for a
     * comment. A guest who may not see it learns no more than of one that never was.
     */
    public function show(int $poll): RedirectResponse
    {
        $viewer = $this->viewerOrGuest();
        $found = Poll::query()->with(PollReader::withPosts())->find($poll);

        if ($found === null || ! PollHost::canView($found, $viewer)) {
            return $viewer === null ? GuestLoginRedirect::response() : abort(404);
        }

        return redirect()->to(PollHost::url($found));
    }

    public function vote(Request $request, int $poll, CastVote $action): JsonResponse|RedirectResponse
    {
        $found = $this->find($poll);
        abort_unless(PollHost::canVote($found, $this->viewer()), 404);
        $input = $request->validate(['option' => ['required', 'integer'], 'chosen' => ['required', 'boolean']]);

        $open = $this->refusing(fn (): bool => $action($this->viewer(), $found, (int) $input['option'], (bool) $input['chosen']));

        return $this->answer($request, $found, $open ? null : __('This poll has ended.'));
    }

    /** Puts the poll away from "Waiting for your answer" of the one who presses; the vote itself stays open to them. */
    public function pass(Request $request, int $poll): RedirectResponse
    {
        $found = $this->find($poll);
        abort_unless(PollHost::canVote($found, $this->viewer()), 404);
        DB::table('poll_passes')->insertOrIgnore(['member_id' => $this->viewer()->getKey(), 'poll_id' => $found->getKey()]);

        return redirect(SameOriginReferer::or($request, route('dashboard')), 303)->with('status', $found->hasEnded() ? __('This poll has ended.') : __('Put away. You can still vote where it was posted.'));
    }

    public function close(Request $request, int $poll, ChangePoll $change): JsonResponse|RedirectResponse
    {
        $found = $this->managed($poll);
        $this->refusing(fn () => $change($this->viewer(), $found, fn (Poll $locked): bool => $locked->hasEnded() ? false : $locked->update(['closed_at' => now()])));

        return $this->answer($request, $found);
    }

    /** A deadline that has passed goes too, or the poll would end again at once. */
    public function reopen(Request $request, int $poll, ChangePoll $change): JsonResponse|RedirectResponse
    {
        $found = $this->managed($poll);
        $this->refusing(fn () => $change($this->viewer(), $found, fn (Poll $locked): bool => $locked->hasEnded() && $locked->update([
            'closed_at' => null,
            'closes_at' => $locked->closes_at?->isFuture() ? $locked->closes_at : null,
        ])));

        return $this->answer($request, $found);
    }

    public function delete(Request $request, int $poll, ChangePoll $change): JsonResponse|RedirectResponse
    {
        $found = $this->managed($poll);
        $this->refusing(fn () => $change($this->viewer(), $found, fn (Poll $locked): bool => (bool) $locked->delete()));

        return $request->wantsJson()
            ? response()->json(['poll' => null])
            : redirect()->to(strtok(PollHost::url($found), '#'))->with('status', __('Poll deleted.'));
    }

    public function voters(Request $request, int $poll, PollVoters $voters, PollTallies $tallies): Response|JsonResponse|RedirectResponse
    {
        $found = $this->find($poll);
        abort_unless($found->shows_names && PollHost::canView($found, $this->viewer()), 404);

        if ($request->wantsJson()) {
            return response()->json(['options' => $voters($found)])->header('Vary', 'Accept');
        }

        // Modern reads the names in place, from this same address: without the Vary, Back to Classic's page shows them as JSON.
        if (SurfaceResolver::resolve($request, 'polls') === SurfaceResolver::MODERN) {
            return redirect()->to(PollHost::url($found));
        }

        $counts = $tallies([$found], null)[$found->getKey()]->counts;

        return response($this->classicPage('polls.voters', [
            'question' => $found->question,
            'options' => array_map(static fn (array $option): array => [...$option, 'count' => $counts[$option['id']] ?? 0], $voters($found)),
            'back' => PollHost::url($found),
        ]))->header('Vary', 'Accept');
    }

    private function find(int $id): Poll
    {
        return Poll::query()->with(PollReader::withPosts())->findOrFail($id);
    }

    private function managed(int $id): Poll
    {
        $poll = $this->find($id);
        abort_unless(PollHost::canManage($poll, $this->viewer()), 404);

        return $poll;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    private function refusing(Closure $write): mixed
    {
        try {
            return $write();
        } catch (PollRefused) {
            abort(404);
        }
    }

    /** The whole poll, so what others chose meanwhile arrives with the answer. */
    private function answer(Request $request, Poll $poll, ?string $refusal = null): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return response()->json([
                'poll' => PollSerializer::poll($this->find((int) $poll->getKey()), $this->viewer()),
                'message' => $refusal,
            ], $refusal === null ? 200 : 409);
        }

        $back = redirect()->to(strtok(SameOriginReferer::or($request, PollHost::url($poll)), '#').'#poll-'.$poll->getKey());

        return $refusal === null ? $back : $back->with('error', $refusal);
    }
}
