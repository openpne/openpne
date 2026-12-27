<?php

declare(strict_types=1);

namespace App\Admin\Http;

use App\Admin\AiProposals\ProposalsScreen;
use App\Admin\Operations\PanelActor;
use App\Features\AiProposals\Actions\ApproveProposal;
use App\Features\AiProposals\Actions\DeclineProposal;
use App\Features\AiProposals\DecisionResult;
use App\Features\AiProposals\ProposalAction;
use App\Http\Controllers\Controller;
use App\Models\AiProposal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The one place a proposal is answered: a signed-in administrator's own press (docs/internals/ai-proposals.md, "The decision"). */
final class ProposalsController extends Controller
{
    public function index(): Response
    {
        abort_unless(ProposalsScreen::canAccess(), 404);

        return Inertia::render('proposals', (new ProposalsScreen)->toProps(PanelActor::current()));
    }

    public function approve(Request $request, AiProposal $proposal, ApproveProposal $approve): RedirectResponse
    {
        $actor = PanelActor::current();
        if (($entry = FreshProof::missing($request, $actor)) !== null) {
            return $entry;
        }
        $shown = (string) $request->validate(['shown' => ['required', 'string', 'max:64']])['shown'];

        return match ($approve($proposal, $actor, $shown)) {
            DecisionResult::Done => self::home('status', match ($proposal->action) {
                ProposalAction::StopLogin => __('The member can no longer log in'),
                ProposalAction::DeletePost => __('The post was deleted.'),
                ProposalAction::ChangeSetting => __('The setting was changed.'),
            }),
            DecisionResult::NotWaiting => self::answered(),
            DecisionResult::ChangedSinceShown => self::home('error', __('This changed while the page was open, so nothing was done. Check it again below.')),
        };
    }

    public function decline(AiProposal $proposal, DeclineProposal $decline): RedirectResponse
    {
        return $decline($proposal, PanelActor::current()) ? self::home('status', __('The proposal was declined. Nothing on the site changed.')) : self::answered();
    }

    /** Those the page showed, by id: one that came in since has not been read. */
    public function declineShown(Request $request, DeclineProposal $decline): RedirectResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'max:100'], 'ids.*' => ['integer', 'min:1']])['ids'];
        $actor = PanelActor::current();
        $declined = AiProposal::query()->whereIntegerInRaw('id', $ids)->get()->filter(static fn (AiProposal $proposal): bool => $decline($proposal, $actor))->count();

        return self::home('status', __('Declined proposals: :n. Nothing on the site changed.', ['n' => $declined]));
    }

    public static function answered(): RedirectResponse
    {
        return self::home('error', __('This proposal has been answered already, or has expired.'));
    }

    /** To the panel's front once the last is answered on a site that lets no AI account propose any more. */
    private static function home(string $kind, string $message): RedirectResponse
    {
        return redirect(ProposalsScreen::canAccess() ? ProposalsScreen::getUrl() : url('/admin'), 303)->with($kind, $message);
    }
}
