<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\ThrottleAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ThrottleAddressTest extends TestCase
{
    #[DataProvider('addresses')]
    public function test_the_address_a_limit_counts_by(string $ip, string $expected): void
    {
        $this->assertSame($expected, ThrottleAddress::fromIp($ip));
    }

    /** @return array<string, array{string, string}> */
    public static function addresses(): array
    {
        return [
            'IPv4' => ['203.0.113.5', '203.0.113.5'],
            'IPv6' => ['2001:db8:1:2:3:4:5:6', '2001:db8:1:2::/64'],
            'the same network, spelled otherwise' => ['2001:0DB8:0001:0002::9', '2001:db8:1:2::/64'],
            'the next network' => ['2001:db8:1:3::9', '2001:db8:1:3::/64'],
            'IPv4-mapped' => ['::ffff:203.0.113.5', '203.0.113.5'],
            'NAT64' => ['64:ff9b::203.0.113.5', '203.0.113.5'],
            'NAT64, local prefix' => ['64:ff9b:1::203.0.113.5', '203.0.113.5'],
            'loopback' => ['::1', '::/64'],
            'nothing' => ['', ''],
        ];
    }
}
