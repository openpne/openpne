<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use App\Models\Member;
use Illuminate\Contracts\Session\Session;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Support\WebAuthn;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Webauthn\PublicKeyCredentialCreationOptions;

final class PasskeyRegistrationBinding implements GrantBinding
{
    /** The key the package's registration request pulls the options from. */
    public const SESSION_KEY = 'passkey.registration_options';

    private ?PublicKeyCredentialCreationOptions $options = null;

    public function __construct(private readonly GenerateRegistrationOptions $generate) {}

    public static function subject(PublicKeyCredentialCreationOptions $options): string
    {
        return Base64UrlSafe::encodeUnpadded($options->challenge);
    }

    /** The options this session holds for a registration not yet sent, which a Classic page offers to continue. */
    public static function held(Session $session): ?PublicKeyCredentialCreationOptions
    {
        $json = $session->get(self::SESSION_KEY);

        try {
            return is_string($json) ? WebAuthn::fromJson($json, PublicKeyCredentialCreationOptions::class) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function check(Member $locked): void {}

    public function bind(Member $locked): string
    {
        $this->options = ($this->generate)($locked);

        return self::subject($this->options);
    }

    public function payload(): array
    {
        return ['options' => WebAuthn::toBrowserArray($this->options())];
    }

    public function committed(Session $session): void
    {
        $session->put(self::SESSION_KEY, WebAuthn::toJson($this->options()));
    }

    private function options(): PublicKeyCredentialCreationOptions
    {
        return $this->options ?? throw new \LogicException('The options are made when the grant is bound.');
    }
}
