<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Features\GroupTalk\TalkCardDelivery;
use App\Jobs\SyncLinkCard;
use App\LinkCard\BodyAttachments;
use App\LinkCard\CardContext;
use App\Models\GroupMessage;
use App\Models\LinkCard;
use App\Support\SameOriginReferer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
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
        $card = $found->getRelationValue('linkCard');
        if (! $card instanceof LinkCard || $card->url !== $link) {
            abort_if($request->wantsJson(), 409);

            return $this->toPage($request)->with('error', __('Could not save. Try again.'));
        }

        // One transaction, so that nobody is told it was not saved when it was. The talk's lock comes first.
        DB::transaction(function () use ($found, $card, $hidden): void {
            if ($found instanceof GroupMessage) {
                TalkCardDelivery::attached($found);
            }

            // Past Eloquent, so updated_at keeps still.
            $found->newQuery()->whereKey($found->getKey())->where('link_card_id', $card->getKey())->toBase()
                ->update(['hidden_link_card_id' => $hidden ? $card->getKey() : null]);
        }, attempts: 3);

        if ($request->wantsJson()) {
            return response()->json(Arr::only(BodyAttachments::for($kind->find($record) ?? abort(404), $viewer), ['linkCard', 'linkCardControl']));
        }

        return $this->toPage($request)->with('status', $hidden ? __('Link preview hidden.') : __('Link preview shown.'));
    }

    private function toPage(Request $request): RedirectResponse
    {
        return redirect()->to(SameOriginReferer::or($request, url('/')));
    }
}
