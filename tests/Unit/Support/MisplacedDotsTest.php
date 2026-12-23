<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\MisplacedDots;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Address;

class MisplacedDotsTest extends TestCase
{
    /** @return list<array{string, string}> */
    public static function misplaced(): array
    {
        return [
            ['a..b@example.com', '"a..b"@example.com'],
            ['a...b.c@example.com', '"a...b.c"@example.com'],
            ['a.@example.com', '"a."@example.com'],
            ['.a@example.com', '".a"@example.com'],
            ['.@example.com', '"."@example.com'],
            ["a!#$%&'*+-/=?^_`{|}~..b@example.com", "\"a!#$%&'*+-/=?^_`{|}~..b\"@example.com"],
        ];
    }

    #[DataProvider('misplaced')]
    public function test_the_local_part_is_quoted_into_an_address_symfony_takes(string $address, string $quoted): void
    {
        $this->assertSame($quoted, MisplacedDots::quoted($address));
        $this->assertSame($quoted, (new Address($quoted))->getAddress());
        $this->assertSame($quoted, MisplacedDots::quoted($quoted));
    }

    /** @return list<array{string}> */
    public static function others(): array
    {
        return [
            [''], ['a'], ['a..b'], ['a@example.com'], ['a.b@example.com'], ['a@example..com'], ['a@.example.com'],
            ['"a..b"@example.com'], ['a..b c@example.com'], ['a..b,c@example.com'], ['a.."b@example.com'],
            ['a..b\\@example.com'], ["a..b\r\n@example.com"], ['あ..b@example.com'], ['a..b@c@example.com'],
            ['Name <a..b@example.com>'],
        ];
    }

    #[DataProvider('others')]
    public function test_any_other_value_is_left_as_it_is(string $value): void
    {
        $this->assertSame($value, MisplacedDots::quoted($value));
    }
}
