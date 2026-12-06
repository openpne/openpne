<?php

namespace Tests\Unit\Auth;

use App\Auth\VerifyPasskeyAssertion;
use Laravel\Passkeys\Actions\VerifyPasskey;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class VerifyPasskeyAssertionTest extends TestCase
{
    /** The override copies the package's check, so an upstream change to it (a security fix) must be read and carried over before the pin moves. */
    public function test_the_package_check_is_still_the_one_the_override_copies(): void
    {
        $method = new ReflectionMethod(VerifyPasskey::class, 'validate');
        $lines = array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1);

        $this->assertSame('339a31897be895a8ddb6c07c95bab2a6dcc607362c26b01b415e8d4422f35874', hash('sha256', implode('', $lines)));
        $this->assertSame(VerifyPasskeyAssertion::class, (new ReflectionMethod(VerifyPasskeyAssertion::class, 'validate'))->class);
    }
}
