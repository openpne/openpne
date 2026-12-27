<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Admin\Look\LookScreen;
use App\Auth\AdminEntry;
use App\Models\Member;
use App\Support\AdminRealm;
use App\Support\SecurityLog;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * In the `web` group, so it covers every admin-realm route, a package's included (docs/internals/administrators.md, "The admin panel").
 */
final class EnsureAdministrator
{
    /** Route names on the admin realm that need no administrator. */
    public const EXEMPT = ['admin.logout'];

    public function __construct(private readonly AuthenticateSession $session) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! AdminRealm::matches($request) || in_array($request->route()?->getName(), self::EXEMPT, true)) {
            return $next($request);
        }

        if ($request->is(LookScreen::PREVIEW_PATH)) {
            // A frame is not sent to the login: signing in would come back to the preview as a page of its own, where nothing works.
            try {
                return $this->admit($request, $next);
            } catch (AuthenticationException) {
                abort(403);
            }
        }

        return $this->admit($request, $next);
    }

    /** @throws AuthenticationException for a guest and a stale session */
    private function admit(Request $request, Closure $next): Response
    {
        $member = Auth::guard('member')->user();
        if ($member === null) {
            throw new AuthenticationException('Unauthenticated.', ['member']);
        }

        // The admin realm's only auth.session: a session whose password hash is stale is signed out
        // before the role is read.
        return $this->session->handle($request, function (Request $request) use ($member, $next): Response {
            if (! $member instanceof Member || ! $member->canAccessAdmin()) {
                SecurityLog::refusal('admin.refused', [
                    'guard' => 'member',
                    'member_id' => $member->getAuthIdentifier(),
                    'method' => $request->method(),
                    'path' => $request->path(),
                ]);
                abort(403);
            }

            if (! AdminEntry::admit($request->session(), $member, StartSession::isBesideThePage($request))) {
                return $this->toEntry($request);
            }

            return $next($request);
        });
    }

    /**
     * Only a GET page visit or an Inertia visit is redirected (docs/internals/administrators.md, "The panel's entry").
     */
    private function toEntry(Request $request): Response
    {
        $visit = $request->isMethod('GET') && StartSession::isPageNavigation($request);
        abort_if($request->is(LookScreen::PREVIEW_PATH), 403);
        abort_unless($visit || $request->hasHeader('X-Inertia'), 403);

        self::returnTo($visit ? $request->fullUrl() : $request->session()->previousUrl());

        return redirect()->route('member.admin_entry');
    }

    public static function returnTo(mixed $back): void
    {
        redirect()->setIntendedUrl(is_string($back) && AdminRealm::matchesUrl($back) ? $back : url('/admin'));
    }
}
