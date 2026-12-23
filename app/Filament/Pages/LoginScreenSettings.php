<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Concerns\HiddenWhenClassicOnly;
use App\Filament\Support\ScreenLink;
use App\Filament\Support\SettingGroupPage;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use App\Support\SurfaceResolver;
use BackedEnum;
use Closure;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Edit the message shown above the sign-in form on the Modern login screen — where a site says what
 * it is to someone who has not signed in yet. `sns_settings` is authoritative and the Markdown is
 * stored verbatim; the login screen renders it through the member-body sanitizer, so unlike the
 * Classic design slots this is not an operator-HTML seam.
 */
class LoginScreenSettings extends SettingGroupPage
{
    use HiddenWhenClassicOnly;

    protected static ?int $navigationSort = 10;

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedArrowRightEndOnRectangle;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Login page settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Login page settings');
    }

    protected function getHeaderActions(): array
    {
        return [ScreenLink::to(LandingPageSettings::class)];
    }

    protected function settingGroup(): SettingGroup
    {
        return SettingGroup::LoginScreen;
    }

    protected function formComponents(): array
    {
        return [$this->buildSection()];
    }

    private function buildSection(): Section
    {
        $key = SnsSettingKey::LoginMessage;

        return Section::make($key->label())
            ->schema([
                Textarea::make($key->value)
                    ->label($key->label())
                    ->rows(10)
                    // With Classic available the copy has to say which login screen this reaches, and
                    // point at the gadget editor for the other one (docs/internals/classic-compatibility.md);
                    // on a modern_only install the operator never sees Classic, so it must not mention surfaces.
                    ->helperText(SurfaceResolver::classicAvailable()
                        ? __('Markdown is available. It is shown above the form on the Modern login screen, which every phone visitor gets; the Classic login screen is edited under Appearance (Classic) > Gadgets.')
                        : __('Markdown is available. It is shown above the form on the login screen.'))
                    // Bounded by bytes: the TEXT column holds 65535 bytes and a character max would let a
                    // multi-byte value overflow it; the no-arg factory makes Filament pass the closure
                    // through as a rule, not inject its arguments.
                    ->rules([
                        fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($key): void {
                            if (strlen((string) $value) > $key->maxBytes()) {
                                $fail(__('The :label value is too large.', ['label' => $key->label()]));
                            }
                        },
                    ]),
            ]);
    }
}
