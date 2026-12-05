<?php

declare(strict_types=1);

namespace App\Auth\Reauth;

use App\Features\Member\Actions\EnableMemberMfa;
use App\Models\Member;
use Illuminate\Contracts\Session\Session;
use Laravel\Fortify\Fortify;

/** `$version` is the `mfa_setup_version` the page drew (docs/internals/security.md, "Member two-factor authentication"). */
final class MfaSetupBinding implements GrantBinding
{
    /** @var array{qrCode: string, secret: string, version: int}|null */
    private ?array $setup = null;

    public function __construct(private readonly EnableMemberMfa $enable, private readonly ?string $version) {}

    public function check(Member $locked): void
    {
        if ($locked->hasEnabledTwoFactorAuthentication() || $this->version !== (string) (int) $locked->mfa_setup_version) {
            throw new ReauthStale;
        }
    }

    public function bind(Member $locked): string
    {
        ($this->enable)($locked);
        $this->setup = self::present($locked);

        return $this->setup['secret'];
    }

    /**
     * Only into the answer to the check or to a wrong code against its grant, never a GET.
     *
     * @return array{qrCode: string, secret: string, version: int}
     */
    public static function present(Member $member): array
    {
        return [
            // A data URI rather than SVG markup, so both surfaces show it as a plain <img>.
            'qrCode' => 'data:image/svg+xml;base64,'.base64_encode($member->twoFactorQrCodeSvg()),
            'secret' => Fortify::currentEncrypter()->decrypt($member->two_factor_secret),
            'version' => (int) $member->mfa_setup_version,
        ];
    }

    /** @return array{qrCode: string, secret: string, version: int} */
    public function payload(): array
    {
        return $this->setup ?? throw new \LogicException('The secret is made when the grant is bound.');
    }

    public function committed(Session $session): void {}
}
