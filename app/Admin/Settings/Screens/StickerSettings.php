<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\Settings\SettingField;
use App\Admin\Settings\SettingSection;
use App\Admin\Settings\SettingsScreen;
use App\Features\Stickers\StickerLook;
use App\Features\Stickers\WordSticker;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use Closure;
use Filament\Support\Icons\Heroicon;

/** The words and the looks members are offered for a word sticker. */
final class StickerSettings extends SettingsScreen
{
    protected static int $navigationSort = 18;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedFaceSmile;

    public static function getNavigationLabel(): string
    {
        return __('Sticker settings');
    }

    public static function groups(): array
    {
        return [SettingGroup::Stickers];
    }

    public function sections(): array
    {
        return [
            SettingSection::of(
                SettingField::textarea(SnsSettingKey::StickerWords, rows: 10, rule: self::checkWords(...))
                    ->help(__('One a line, up to :length characters each and :lines lines, offered in this order. Members can also type words of their own. Empty it to go back to the standard words.', ['length' => WordSticker::MAX_LENGTH, 'lines' => WordSticker::MAX_WORDS])),
                SettingField::checks(SnsSettingKey::StickerLooks, array_combine(
                    StickerLook::values(),
                    array_map(static fn (StickerLook $look): string => $look->label(), StickerLook::cases()),
                ))->help(__('A look switched off is no longer offered. Stickers already sent keep theirs.')),
            ),
        ];
    }

    private static function checkWords(string $attribute, mixed $value, Closure $fail): void
    {
        $words = is_string($value) ? WordSticker::lines($value) : [];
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
