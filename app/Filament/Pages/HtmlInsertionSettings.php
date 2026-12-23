<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Support\ScreenLink;
use App\Filament\Support\SettingGroupPage;
use App\Support\OperatorContent;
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
 * Edits the operator HTML the Modern root view prints raw (docs/internals/security.md, "Administrator content").
 */
class HtmlInsertionSettings extends SettingGroupPage
{
    protected static ?int $navigationSort = 9;

    public static function canAccess(): bool
    {
        return parent::canAccess() && OperatorContent::rawHtml() && SurfaceResolver::modernAvailable();
    }

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedCodeBracket;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('HTML insertion settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('HTML insertion settings');
    }

    public function getSubheading(): ?string
    {
        return SurfaceResolver::coexists()
            ? __('Printed as written on every Modern screen outside the admin panel, which every phone visitor gets, the login screen included. A screen loads it once when opened and keeps it while the visitor moves on, so a script does not run again and a change shows only after a reload. The Classic screens take theirs from Custom CSS & HTML, which runs on every page.')
            : __('Printed as written on every screen outside the admin panel, the login screen included. A screen loads it once when opened and keeps it while the visitor moves on, so a script does not run again and a change shows only after a reload.');
    }

    protected function getHeaderActions(): array
    {
        return [ScreenLink::to(DesignSettings::class)];
    }

    protected function settingGroup(): SettingGroup
    {
        return SettingGroup::ModernInsert;
    }

    protected function formComponents(): array
    {
        return [Section::make()->schema(array_map($this->field(...), SnsSettingKey::inGroup(SettingGroup::ModernInsert)))];
    }

    private function field(SnsSettingKey $key): Textarea
    {
        return Textarea::make($key->value)
            ->label($key->label())
            ->rows(8)
            // The no-arg factory makes Filament pass the closure through as a rule, not inject its arguments.
            ->rules([
                fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($key): void {
                    if (strlen((string) $value) > $key->maxBytes()) {
                        $fail(__('The :label value is too large.', ['label' => $key->label()]));
                    }
                },
            ]);
    }
}
