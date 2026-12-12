<?php

namespace Tests\Unit\Upgrade;

use App\Features\Auth\RegistrationMode;
use App\Upgrade\Runner\RegistrationModeSelection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RegistrationModeSelectionTest extends TestCase
{
    private const ER = RegistrationModeSelection::ENABLE_REGISTRATION;

    private const IM = RegistrationModeSelection::INVITE_MODE;

    /** @return array<string, array{array<string, ?string>, RegistrationMode, ?string}> */
    public static function table(): array
    {
        return [
            'no rows: both OpenPNE 3 defaults' => [[], RegistrationMode::Invite, null],
            'suspended' => [[self::ER => '0', self::IM => '2'], RegistrationMode::Closed, null],
            'mobile only' => [[self::ER => '1', self::IM => '2'], RegistrationMode::Closed, null],
            'blank registration' => [[self::ER => '', self::IM => '2'], RegistrationMode::Closed, self::ER],
            'unknown registration' => [[self::ER => '4'], RegistrationMode::Closed, self::ER],
            'padded registration' => [[self::ER => '03', self::IM => '1'], RegistrationMode::Closed, self::ER],
            'pc only, no invite mode row' => [[self::ER => '2'], RegistrationMode::Invite, null],
            'pc only, invite mode 1' => [[self::ER => '2', self::IM => '1'], RegistrationMode::Invite, null],
            'both, invite mode 1' => [[self::ER => '3', self::IM => '1'], RegistrationMode::Invite, null],
            'NULL registration reads as its default' => [[self::ER => null, self::IM => '2'], RegistrationMode::Open, null],
            'invite mode 0' => [[self::IM => '0'], RegistrationMode::AdminOnly, null],
            'invite mode NULL reads as 0' => [[self::IM => null], RegistrationMode::AdminOnly, null],
            'invite mode blank reads as 0' => [[self::IM => ''], RegistrationMode::AdminOnly, null],
            'invite mode 2' => [[self::ER => '2', self::IM => '2'], RegistrationMode::Open, null],
            'unknown invite mode' => [[self::ER => '3', self::IM => '3'], RegistrationMode::AdminOnly, self::IM],
            'padded invite mode' => [[self::IM => ' 2'], RegistrationMode::AdminOnly, self::IM],
        ];
    }

    /** @param  array<string, ?string>  $rows */
    #[DataProvider('table')]
    public function test_decides_the_mode_from_the_two_rows(array $rows, RegistrationMode $mode, ?string $unreadable): void
    {
        $this->assertSame([$mode, $unreadable], RegistrationModeSelection::decide($rows));
    }

    public function test_report_values_stay_ascii(): void
    {
        $message = RegistrationModeSelection::unreadableMessage(self::IM, "\u{FF12}\u{202E}", RegistrationMode::AdminOnly);

        $this->assertStringContainsString('= "\\uff12\\u202e" is not', $message);
    }

    public function test_the_invite_mode_of_a_mail_address_login_switched_off_is_not_read(): void
    {
        $off = RegistrationModeSelection::MAIL_AUTH_PLUGIN;

        $this->assertSame([RegistrationMode::AdminOnly, $off], RegistrationModeSelection::decide([self::IM => '2'], false));
        $this->assertSame([RegistrationMode::AdminOnly, $off], RegistrationModeSelection::decide([], false));
        $this->assertSame([RegistrationMode::Closed, null], RegistrationModeSelection::decide([self::ER => '0', self::IM => '2'], false));

        $pc = RegistrationModeSelection::MAIL_ENABLE_PC;
        foreach (['0', '', null] as $off) {
            $this->assertSame([RegistrationMode::AdminOnly, $pc], RegistrationModeSelection::decide([self::IM => '2', $pc => $off]));
        }
        foreach (['1', '00'] as $on) {
            $this->assertSame([RegistrationMode::Open, null], RegistrationModeSelection::decide([self::IM => '2', $pc => $on]));
        }
    }
}
