<?php

namespace App\Auth;

use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthLogin;
use App\Http\Middleware\SignInThroughProxy;
use App\Models\Member;
use App\Models\ReauthEnding;
use App\Session\MemberSessionLifetime;
use App\Support\CookiePrefix;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\SessionGuard as BaseSessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Foundation\Application;

/**
 * The framework derives both names from `static::class`, so each pins the framework class: a
 * subclass hash would rename the session login key and sign everyone out.
 */
class SessionGuard extends BaseSessionGuard
{
    /** False: no remember-me cookie is issued or read (docs/internals/sessions.md, "Lifetimes"). */
    private bool $recallerEnabled = true;

    /** Minutes after sign-in at which the session stops naming its user; null for no limit. */
    private ?int $absoluteMinutes = null;

    /**
     * Must stay in step with AuthManager::createSessionDriver().
     *
     * @param  array<string, mixed>  $config
     */
    public static function make(Application $app, string $name, array $config): self
    {
        $guard = new self(
            $name,
            $app['auth']->createUserProvider($config['provider'] ?? null),
            $app['session.store'],
            rehashOnLogin: $app['config']->get('hashing.rehash_on_login', true),
            timeboxDuration: $app['config']->get('auth.timebox_duration', 200000),
            hashKey: $app['config']->get('app.key'),
        );

        $guard->setCookieJar($app['cookie']);
        $guard->setDispatcher($app['events']);
        $guard->setRequest($app->refresh('request', $guard, 'setRequest'));

        if (isset($config['remember'])) {
            $guard->setRememberDuration($config['remember']);
        }

        $guard->recallerEnabled = (bool) ($config['recaller'] ?? true);
        $guard->absoluteMinutes = empty($config['absolute_lifetime']) ? null : MemberSessionLifetime::absoluteMinutes();

        return $guard;
    }

    public function getName()
    {
        return 'login_'.$this->name.'_'.sha1(BaseSessionGuard::class);
    }

    public function getRecallerName()
    {
        return CookiePrefix::apply('remember_'.$this->name.'_'.sha1(BaseSessionGuard::class));
    }

    /**
     * The framework's own, with the revocation check placed before the Authenticated event, whose
     * listener records the last login (docs/internals/sessions.md, "Revocation").
     */
    public function user()
    {
        if ($this->loggedOut) {
            return null;
        }

        if ($this->user !== null) {
            return $this->user;
        }

        $this->forgetLegacyRecaller();
        $this->endOverAgeLogin();

        $id = $this->session->get($this->getName());

        if ($id !== null && ($user = $this->provider->retrieveById($id)) !== null) {
            if ($this->revoked($user)) {
                $this->endRevokedLogin($user);

                return null;
            }

            $this->user = $user;
            $this->fireAuthenticatedEvent($user);
        }

        if ($this->user === null && ($recaller = $this->recaller()) !== null) {
            $this->user = $this->userFromRecaller($recaller);

            if ($this->user) {
                $this->updateSession($this->user->getAuthIdentifier());
                $this->recordGeneration($this->user);

                $this->fireLoginEvent($this->user, true);
            }
        }

        return $this->user;
    }

    /** The generation recorded is the one on the instance whose credentials were checked, not a fresh read. */
    public function login(Authenticatable $user, $remember = false)
    {
        $this->endReplacedLogin();

        // Before the parent's Login event: a listener that reads the guard would otherwise judge the new login by the old values.
        $this->recordGeneration($user);
        // Stamped even with no absolute lifetime here: ReauthLogin::holds() judges a grant's login by it.
        $this->session->put($this->signedInAtKey(), now()->getTimestamp());
        $this->session->put($this->loginKeyName(), bin2hex(random_bytes(16)));
        $this->session->forget([ReauthGrants::SLOT, $this->withdrawalStartedKey(), SignInThroughProxy::SESSION_KEY]);
        if ($this->name === 'member') {
            KnownBrowsers::beginLogin($this->session);
        }

        parent::login($user, $remember && $this->recallerEnabled);
    }

    /** Nobody is signed in for the rest of this request, while the session keeps its login for the next. */
    public function actAsGuest(): void
    {
        $this->user = null;
        $this->loggedOut = true;
    }

    /** Set in a session whose login ended because its member's withdrawal started. */
    public function withdrawalStartedKey(): string
    {
        return $this->getName().'_withdrawal_started';
    }

    public function generationKey(): string
    {
        return $this->getName().'_generation';
    }

    /** Names this login, not this session: it survives an id regeneration and changes with each sign-in (docs/internals/security.md, "Grants"). */
    public function loginKeyName(): string
    {
        return $this->getName().'_login';
    }

    public function signedInAtKey(): string
    {
        return $this->getName().'_at';
    }

    public function absoluteMinutes(): ?int
    {
        return $this->absoluteMinutes;
    }

    protected function recaller()
    {
        return $this->recallerEnabled ? parent::recaller() : null;
    }

    private function recordGeneration(Authenticatable $user): void
    {
        $this->session->put($this->generationKey(), $user instanceof Member ? (int) ($user->session_generation ?? 0) : 0);
    }

    /** A session that predates the generation carries none and counts as 0, the column's default. */
    private function revoked(Authenticatable $user): bool
    {
        return $user instanceof Member
            && ($user->is_login_rejected || (int) $this->session->get($this->generationKey(), 0) !== (int) ($user->session_generation ?? 0)
                || $this->broughtBack());
    }

    /**
     * Whether a logout ended this login and a request then under way saved its session again
     * (docs/internals/sessions.md, "Revocation"). The array driver keeps nothing from one request to the next.
     */
    private function broughtBack(): bool
    {
        if ($this->name !== 'member' || config('session.driver') === 'array') {
            return false;
        }

        $key = ReauthLogin::key($this->session);

        return $key !== null && ReauthEnding::whereKey($key)->exists();
    }

    /** Keeps the CSRF token, as an over-age session does, and drops the rest, so nothing it held carries into a later sign-in on this device. */
    private function endRevokedLogin(Authenticatable $user): void
    {
        $token = $this->session->token();
        $this->session->flush();
        if (is_string($token)) {
            $this->session->put('_token', $token);
        }
        if ($user instanceof Member && $user->withdrawal_started_at !== null) {
            $this->session->put($this->withdrawalStartedKey(), true);
        }

        $this->loggedOut = true;

        // After the state is cleared: a listener that asks for the user must not re-enter this check.
        $this->events?->dispatch(new CurrentDeviceLogout($this->name, $user));
    }

    /**
     * A login still named in this session when another begins ends as a logout would, so nothing its
     * session copies still carry stays usable; the login routes are guest-only, so this is rare.
     */
    private function endReplacedLogin(): void
    {
        $previous = $this->session->get($this->getName());
        $identifier = $this->session->get($this->loginKeyName());

        if ($this->name === 'member' && $previous !== null && is_string($identifier) && $identifier !== '') {
            $signedInAt = $this->session->get($this->signedInAtKey());
            ReauthLogin::end((int) $previous, $identifier, is_int($signedInAt) ? $signedInAt : null);
        }

        if ($previous !== null) {
            $this->session->forget(['authToken', 'authRequest']);
        }
    }

    /**
     * An over-age session loses its login key but is not invalidated: the CSRF token stands, so the
     * request that finds it expired is answered as any guest's rather than with a 419.
     */
    private function endOverAgeLogin(): void
    {
        if ($this->absoluteMinutes === null || ! $this->session->has($this->getName())) {
            return;
        }

        $signedInAt = $this->session->get($this->signedInAtKey());

        // A session opened before the stamp existed starts its clock now.
        if (! is_int($signedInAt)) {
            $this->session->put($this->signedInAtKey(), now()->getTimestamp());

            return;
        }

        if (now()->getTimestamp() - $signedInAt > $this->absoluteMinutes * 60) {
            $this->session->forget([$this->getName(), $this->signedInAtKey()]);
        }
    }

    /** With recaller() answering null the framework's own logout no longer clears the cookie. */
    private function forgetLegacyRecaller(): void
    {
        if ($this->recallerEnabled || $this->request === null || ! $this->request->cookies->has($this->getRecallerName())) {
            return;
        }

        $jar = $this->getCookieJar();
        if (! $jar->hasQueued($this->getRecallerName())) {
            $jar->queue($jar->forget($this->getRecallerName()));
        }
    }
}
