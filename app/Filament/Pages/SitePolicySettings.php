<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Support\SettingGroupPage;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use BackedEnum;
use Closure;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/**
 * Edit the terms of service and privacy policy shown on the public policy pages. The Markdown is
 * stored verbatim and rendered through the member-body sanitizer, so — like the login screen
 * message and unlike the Classic design slots — this is not an operator-HTML seam.
 */
class SitePolicySettings extends SettingGroupPage
{
    protected static ?int $navigationSort = 5;

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedDocumentText;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Site policy settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Site policy settings');
    }

    protected function settingGroup(): SettingGroup
    {
        return SettingGroup::SitePolicy;
    }

    protected function formComponents(): array
    {
        return [
            Section::make()
                ->description(__('Markdown is available. Both pages are public — a signed-out visitor can read them.'))
                ->schema(array_map(
                    fn (SnsSettingKey $key): Textarea => $this->buildField($key),
                    SnsSettingKey::inGroup(SettingGroup::SitePolicy),
                )),
        ];
    }

    private function buildField(SnsSettingKey $key): Textarea
    {
        return Textarea::make($key->value)
            ->label($key->label())
            ->rows(15)
            // Bounded by bytes: the TEXT column holds 65535 bytes and a character max would let a
            // multi-byte value overflow it; the no-arg factory makes Filament pass the closure through
            // as a rule, not inject its arguments.
            ->rules([
                fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($key): void {
                    if (strlen((string) $value) > $key->maxBytes()) {
                        $fail(__('The :label value is too large.', ['label' => $key->label()]));
                    }
                },
            ]);
    }
}
