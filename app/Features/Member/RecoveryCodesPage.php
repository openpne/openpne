<?php

namespace App\Features\Member;

use App\Models\Member;
use App\Support\SurfaceResolver;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * What reaches the recovery codes page through the session: a fingerprint of a freshly minted set,
 * never a code (docs/internals/security.md, "Member two-factor authentication").
 */
final class RecoveryCodesPage
{
    private const REVEAL = 'recovery_codes.reveal';

    private const MOVE = 'recovery_codes.move';

    private const ARRIVED_FROM = 'recovery_codes.from';

    private const PANEL = 'recovery_codes.panel';

    private const NOTICE = 'recovery_codes.notice';

    /** Must be taken from the locked row right after the mint, so it names the set that action wrote. */
    public static function fingerprint(Member $member): string
    {
        return hash('sha256', $member->getKey().'|'.$member->getAttribute('two_factor_recovery_codes'));
    }

    public static function reveal(Session $session, string $fingerprint): void
    {
        $session->flash(self::REVEAL, $fingerprint);
    }

    /**
     * Null unless the stored set is still the flashed one, compared and decrypted from the same read.
     *
     * @return list<string>|null
     */
    public static function revealedCodes(Member $viewer, Session $session): ?array
    {
        $flashed = $session->get(self::REVEAL);

        return is_string($flashed) && hash_equals(self::fingerprint($viewer), $flashed) ? $viewer->recoveryCodes() : null;
    }

    /** The registration answers JSON and the page reloads, so the passkeys page redirects on its behalf. */
    public static function moveAfterRegistration(Session $session): void
    {
        $session->flash(self::MOVE, true);
        $session->flash(self::ARRIVED_FROM, 'passkey');
    }

    /** Only the request right after the registration moves: the flag itself is not kept. */
    public static function takeMove(Session $session): bool
    {
        if ($session->get(self::MOVE) !== true) {
            return false;
        }

        $session->keep([self::REVEAL, self::ARRIVED_FROM, self::PANEL]);

        return true;
    }

    public static function arriveFromConfirm(Session $session): void
    {
        $session->flash(self::ARRIVED_FROM, 'mfa');
    }

    /** @return 'passkey'|'mfa'|null */
    public static function arrivedFrom(Session $session): ?string
    {
        $from = $session->get(self::ARRIVED_FROM);

        return in_array($from, ['passkey', 'mfa'], true) ? $from : null;
    }

    /** An administrator sent to set up a second factor goes on to the panel from the codes. */
    public static function leadToPanel(Session $session, ?string $url): void
    {
        if ($url !== null) {
            $session->flash(self::PANEL, $url);
        }
    }

    public static function panelUrl(Session $session): ?string
    {
        $url = $session->get(self::PANEL);

        return is_string($url) ? $url : null;
    }

    /** @param  'remake'|'unusable'  $notice */
    public static function noticeAfterRemoval(Session $session, string $notice): void
    {
        $session->flash(self::NOTICE, $notice);
    }

    /** @return 'remake'|'unusable'|null */
    public static function notice(Session $session): ?string
    {
        $notice = $session->get(self::NOTICE);

        return in_array($notice, ['remake', 'unusable'], true) ? $notice : null;
    }

    public static function redirect(Request $request): RedirectResponse
    {
        return redirect()->to(self::url($request));
    }

    public static function url(Request $request): string
    {
        return SurfaceResolver::resolve($request, 'member') === SurfaceResolver::CLASSIC
            ? route('member.config', ['category' => MemberConfigCategory::RecoveryCodes->value])
            : route('member.config.recovery-codes.edit');
    }
}
