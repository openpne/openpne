<?php

declare(strict_types=1);

namespace App\Features\Notifications;

use App\Features\Notifications\Actions\RegisterPushDevice;
use App\Http\Controllers\Controller;
use App\Http\Requests\Notifications\StorePushSubscriptionRequest;
use App\Notifications\Push\WebPushConfig;
use App\Rules\PushEndpoint;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Minishlink\WebPush\ContentEncoding;

/** The client is a fire-and-forget fetch, not an Inertia visit, so both return 204 with no body. */
class PushSubscriptionController extends Controller
{
    public function store(StorePushSubscriptionRequest $request, RegisterPushDevice $register): Response
    {
        abort_unless(WebPushConfig::configured(), 404);

        $register(
            $this->viewer(),
            $request->session(),
            (string) $request->validated('endpoint'),
            (string) $request->validated('keys.p256dh'),
            (string) $request->validated('keys.auth'),
            $request->validated('contentEncoding') ?? ContentEncoding::aes128gcm->value,
        );

        return response()->noContent();
    }

    public function destroy(Request $request): Response
    {
        abort_unless(WebPushConfig::configured(), 404);

        // The store's shape short of its numeric host check: the column is ascii, and a value it could
        // not hold is not a no-op lookup on MySQL but a collation error.
        $request->validate(['endpoint' => ['required', 'string', new PushEndpoint(refuseNumericHosts: false)]]);

        // Owner-scoped by the relation: an endpoint belonging to someone else is not this member's
        // to drop, and unsubscribing a device it does not hold is a no-op either way.
        $this->viewer()->deletePushSubscription((string) $request->input('endpoint'));

        return response()->noContent();
    }
}
