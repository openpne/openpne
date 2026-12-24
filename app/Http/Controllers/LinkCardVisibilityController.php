<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Features\GroupTalk\TalkCardDelivery;
use App\Jobs\SyncLinkCard;
use App\LinkCard\BodyAttachments;
use App\LinkCard\CardContext;
use App\Models\Concerns\CarriesLinkCards;
use App\Models\GroupMessage;
use App\Support\SameOriginReferer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The author of a body takes its card off, or puts it back (docs/internals/link-cards.md, "Taking a card off").
 * JSON where it is asked for, and otherwise back to the page a Classic form was pressed on. Every refusal is a 404.
 */
class LinkCardVisibilityController extends Controller
{
    public function __invoke(Request $request, string $context, int $record): JsonResponse|RedirectResponse
    {
        $kind = CardContext::fromSlug($context);
        abort_unless($kind !== null && $kind->feature()->enabled(), 404);

        $viewer = $this->viewer();
        $found = $kind->find($record);
        abort_unless($found !== null && $kind->canView($found, $viewer) && (int) $found->getAttribute('member_id') === (int) $viewer->getKey(), 404);

        ['hidden' => $hidden, 'link' => $link] = $request->validate(['hidden' => ['required', 'boolean'], 'link' => ['required', 'string']]);
        $hidden = (bool) $hidden;

        // An edit takes the card off the row until the job has read the new body, while the page still draws it.
        if ($found->getAttribute('link_card_synced_at') === null) {
            SyncLinkCard::dispatchSync($found::class, $record);
            $found->refresh();
        }

        // A page drawn before the link was changed is about a card that is no longer here.
        $card = ($found->attachedCards()[$link] ?? null)?->card;
        if ($card === null) {
            abort_if($request->wantsJson(), 409);

            return $this->toPage($request)->with('error', __('Could not save. Try again.'));
        }

        // One transaction, so that nobody is told it was not saved when it was. The talk's lock comes first.
        DB::transaction(function () use ($found, $card, $hidden): void {
            if ($found instanceof GroupMessage) {
                TalkCardDelivery::attached($found);
            }

            // The first link's card may be a line's too, and then both rows say the same.
            if ($found instanceof CarriesLinkCards) {
                $found->linkCards()->newPivotStatementForId($card->getKey())->update(['is_hidden' => $hidden]);
            }

            // Past Eloquent, so updated_at keeps still. An edit saved meanwhile has cleared link_card_id, and still remembers what is hidden.
            $found->newQuery()->whereKey($found->getKey())->where($hidden ? 'link_card_id' : 'hidden_link_card_id', $card->getKey())->toBase()
                ->update(['hidden_link_card_id' => $hidden ? $card->getKey() : null]);
        }, attempts: 3);

        if ($request->wantsJson()) {
            return response()->json(BodyAttachments::cardAt($link, $kind->find($record) ?? abort(404), $viewer));
        }

        return $this->toPage($request)->with('status', $hidden ? __('Link preview hidden.') : __('Link preview shown.'));
    }

    private function toPage(Request $request): RedirectResponse
    {
        return redirect()->to(SameOriginReferer::or($request, url('/')));
    }
}
