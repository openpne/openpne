<?php

namespace App\Features\Notifications;

use App\Features\Notifications\Queries\CountUnreadNotifications;
use App\Features\Notifications\Queries\VisibleNotifications;
use App\Features\Notifications\Serializers\NotificationFeedSerializer;
use App\Http\Controllers\Concerns\RespondsWithSurface;
use App\Http\Controllers\Controller;
use App\Support\SameOriginReferer;
use App\Support\Stream\StreamProps;
use App\Support\Stream\StreamQuery;
use App\Support\Stream\StreamRequest;
use App\Support\SurfaceResolver;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Opening the feed marks nothing read; opening a row does, as does an explicit mark-all-read
 * (docs/internals/notifications.md, "The three layers").
 */
class NotificationFeedController extends Controller
{
    use DetectsConcurrencyErrors;
    use RespondsWithSurface;

    private const PAGE = 30;

    public function index(Request $request, CountUnreadNotifications $unread): View|Response|RedirectResponse
    {
        if ($redirect = StreamRequest::legacyPageRedirect($request)) {
            return $redirect;
        }
        $viewer = $this->viewer();
        $before = StreamRequest::before($request);
        $page = StreamQuery::older(VisibleNotifications::apply($viewer->notifications()), $before, self::PAGE);
        $older = $page->olderCursor();

        return $this->respondWith($request, 'notifications', [
            // Counted over the whole feed, not the header center's window: this page pages past it.
            SurfaceResolver::CLASSIC => fn (): View => view('notifications.index', [
                'feed' => NotificationFeedSerializer::classicRows($page, $viewer),
                'unreadCount' => $unread($viewer),
                'olderUrl' => $older === null ? null : route('notifications.index', ['before' => (string) $older]),
                'newerUrl' => $before === null ? null : route('notifications.index'),
            ]),
            SurfaceResolver::MODERN => fn (): Response => Inertia::render('notifications/index', [
                'feed' => NotificationFeedSerializer::stream($page, $before, $viewer),
                'streamGeneration' => StreamProps::generation(),
                'headUrl' => $before === null ? null : route('notifications.index'),
            ]),
        ]);
    }

    public function open(string $notification): RedirectResponse
    {
        /** @var ?DatabaseNotification $row */
        $row = $this->viewer()->notifications()->whereKey($notification)->first();

        // A missing row returns to the feed rather than erroring; only a row that exists but
        // belongs to a switched-off unit is refused (docs/internals/notifications.md, "The three
        // layers").
        if ($row === null) {
            return redirect()->route('notifications.index');
        }
        abort_if(VisibleNotifications::hides($row), 404);

        $row->markAsRead();

        return redirect(NotificationFeedSerializer::targetUrl($row) ?? route('notifications.index'));
    }

    public function readAll(Request $request): RedirectResponse
    {
        // InnoDB can roll this statement back when a reaction row is replaced under it
        // (docs/internals/notifications.md, "Reaction rows").
        retry(3, fn () => VisibleNotifications::apply($this->viewer()->unreadNotifications())->update(['read_at' => now()]),
            when: fn (Throwable $e): bool => $this->causedByConcurrencyError($e));

        return redirect(SameOriginReferer::or($request, route('notifications.index')));
    }
}
