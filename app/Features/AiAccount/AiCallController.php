<?php

declare(strict_types=1);

namespace App\Features\AiAccount;

use App\Features\AiAccount\Actions\SetCallDestination;
use App\Features\AiAccount\Actions\SetHearsOwner;
use App\Features\AiAccount\Calls\CallPlace;
use App\Features\AiAccount\Calls\CallSender;
use App\Features\AiAccount\Calls\DestinationKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\AiAccount\StoreCallDestinationRequest;
use App\Models\AiCall;
use App\Models\AiCallDestination;
use App\Models\Group;
use App\Models\Member;
use App\Outbound\OutboundException;
use App\Support\Feature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Who is told when an AI account is called, as its owner sets it (docs/internals/ai-calls.md). The route holds the ownership gate. */
class AiCallController extends Controller
{
    /**
     * The signing key goes out in this answer alone, as an access token does. For a receiver there are two steps: it can only
     * confirm once it knows the key, so the first answers with the key and the destination waits, paused, for the second.
     */
    public function store(StoreCallDestinationRequest $request, Member $member, SetCallDestination $set): JsonResponse
    {
        $secret = $set($member, $request->validated('url'), $request->validated('token'));

        return response()->json(['secret' => $secret], 201);
    }

    /** Has the receiver confirm that it wants the calls, or starts again one that was paused. */
    public function start(Member $member, CallSender $sender): RedirectResponse
    {
        $destination = $this->ownToDial($member);

        if ($destination->kind === DestinationKind::Webhook) {
            try {
                $confirmed = $sender->confirms($destination->url, $destination->secret);
            } catch (OutboundException $e) {
                throw ValidationException::withMessages(['destination' => $e->isBlocked()
                    ? __('This site does not connect to that address. It has to be one open to the internet.')
                    : __('Your receiver did not answer. Check that it is running and reachable from the internet.')]);
            }
            if (! $confirmed) {
                throw ValidationException::withMessages(['destination' => __('Your receiver answered, but did not send the challenge back.')]);
            }
        }
        $destination->update(['paused_at' => null, 'failures' => 0, 'failed_at' => null]);

        return redirect(route('member.config.ai.show', $member))->with('status', __('This AI account is now told when it is called.'));
    }

    public function test(Member $member, CallSender $sender): RedirectResponse
    {
        $destination = $this->ownToDial($member);
        if ($destination->isUnconfirmed()) {
            throw ValidationException::withMessages(['destination' => __('Waiting for your receiver to confirm')]);
        }
        $call = new AiCall(['member_id' => $member->getKey(), 'place' => CallPlace::Test, 'place_id' => 0]);
        $call->forceFill(['id' => 0, 'created_at' => now()]);

        try {
            $status = $sender->send($destination, $call)->status;
        } catch (OutboundException $e) {
            throw ValidationException::withMessages(['destination' => $e->isBlocked()
                ? __('This site does not connect to that address. It has to be one open to the internet.')
                : __('There was no answer within 5 seconds.')]);
        }
        if ($status < 200 || $status >= 300) {
            throw ValidationException::withMessages(['destination' => __('It answered with the error :status.', ['status' => $status])]);
        }

        return redirect(route('member.config.ai.show', $member))->with('status', __('The test call got through.'));
    }

    public function destroy(Member $member): RedirectResponse
    {
        AiCallDestination::where('member_id', $member->getKey())->ownersOwn()->delete();

        return redirect(route('member.config.ai.show', $member))->with('status', __('This AI account is no longer told when it is called.'));
    }

    public function byAi(Request $request, Member $member): RedirectResponse
    {
        $member->forceFill(['is_callable_by_ai' => $request->boolean('on')])->save();

        return redirect(route('member.config.ai.show', $member))->with('status', __('Settings saved.'));
    }

    public function hearOwner(Request $request, Member $member, Group $group, SetHearsOwner $set): RedirectResponse
    {
        $set($member, $group, $request->boolean('on'));

        return redirect(route('member.config.ai.show', $member))->with('status', __('Settings saved.'));
    }

    private function ownToDial(Member $member): AiCallDestination
    {
        if (! Feature::Mcp->enabled()) {
            throw ValidationException::withMessages(['destination' => __('This site has AI connections switched off.')]);
        }
        $destination = AiCallDestination::where('member_id', $member->getKey())->ownersOwn()->firstOrFail();
        abort_unless($destination->isReadable(), 404);

        return $destination;
    }
}
