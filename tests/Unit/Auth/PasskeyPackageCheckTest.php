<?php

namespace Tests\Unit\Auth;

use App\Auth\StorePasskeyAttestation;
use App\Auth\VerifyPasskeyAssertion;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Actions\VerifyPasskey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class PasskeyPackageCheckTest extends TestCase
{
    /**
     * The overrides copy the package's checks, so an upstream change to one (a security fix) must be read and carried over before the pin moves.
     *
     * @param  class-string  $package
     * @param  class-string  $override
     */
    #[DataProvider('checks')]
    public function test_the_package_check_is_still_the_one_the_override_copies(string $package, string $override, string $hash): void
    {
        $method = new ReflectionMethod($package, 'validate');
        $lines = array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);

        $this->assertSame($hash, hash('sha256', implode('', $lines)));
        $this->assertSame($override, (new ReflectionMethod($override, 'validate'))->class);
    }

    /** @return array<string, array{class-string, class-string, string}> */
    public static function checks(): array
    {
        return [
            'sign-in' => [VerifyPasskey::class, VerifyPasskeyAssertion::class, '19efce3b7fcb3d8e40bf29a2690f0d094b7d540d9905cc035fbc7cafe330c2aa'],
            'registration' => [StorePasskey::class, StorePasskeyAttestation::class, 'ee4776508c66fd2bd7a41e664d1640a6bfcfb601f1978e35b1319ebf09ec40bc'],
        ];
    }
}
