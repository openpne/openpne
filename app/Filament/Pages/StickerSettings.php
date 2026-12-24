<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Features\Stickers\StickerLook;
use App\Features\Stickers\WordSticker;
use App\Filament\Support\SettingGroupPage;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use BackedEnum;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/** The words and the looks members are offered for a word sticker. */
class StickerSettings extends SettingGroupPage
{
    protected static ?int $navigationSort = 17;

    public static function getNavigationIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedFaceSmile;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Sticker settings');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Sticker settings');
    }

    protected function settingGroup(): SettingGroup
    {
        return SettingGroup::Stickers;
    }

    protected function formComponents(): array
    {
        return [
            Section::make()->schema([
                Textarea::make(SnsSettingKey::StickerWords->value)
                    ->label(SnsSettingKey::StickerWords->label())
                    ->helperText(__('One a line, up to :length characters each and :lines lines, offered in this order. Members can also type words of their own. Empty it to go back to the standard words.', ['length' => WordSticker::MAX_LENGTH, 'lines' => WordSticker::MAX_WORDS]))
                    ->rows(10)
                    ->rules([fn (): Closure => self::checkWords(...)]),
                CheckboxList::make(SnsSettingKey::StickerLooks->value)
                    ->label(SnsSettingKey::StickerLooks->label())
                    ->helperText(__('A look switched off is no longer offered. Stickers already sent keep theirs.'))
                    ->options(array_combine(StickerLook::values(), array_map(static fn (StickerLook $look): string => $look->label(), StickerLook::cases())))
                    ->columns(2)
                    ->required(),
            ]),
        ];
    }

    private static function checkWords(string $attribute, mixed $value, Closure $fail): void
    {
        $words = WordSticker::lines((string) $value);
        if (count($words) > WordSticker::MAX_WORDS) {
            $fail(__('Up to :max lines can be saved.', ['max' => WordSticker::MAX_WORDS]));
        }
        foreach ($words as $word) {
            if (mb_strlen($word) > WordSticker::MAX_LENGTH) {
                $fail(__('":word" is longer than :length characters.', ['word' => $word, 'length' => WordSticker::MAX_LENGTH]));
            }
        }
    }
}
