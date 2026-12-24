<?php

declare(strict_types=1);

namespace App\Filament\Resources\SiteReactions\Schemas;

use App\Features\Reactions\ReactionColor;
use App\Features\Reactions\ReactionEffect;
use App\Features\Reactions\ReactionKind;
use App\Files\SniffedType;
use App\Files\UploadLimit;
use App\Models\SiteReaction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

/**
 * The preview reads the fields in the browser, so it follows each keystroke with no round trip. An
 * emoji's own row offers only its effect and its switch: its face is the emoji.
 */
class SiteReactionForm
{
    /** What still fits a phone's row beside other chips. */
    private const WORD_LENGTH = 12;

    private const PICTURE_NAME_LENGTH = 20;

    private const PICTURE_KILOBYTES = 1024;

    public static function configure(Schema $schema): Schema
    {
        $maxDimension = UploadLimit::dimension();

        return $schema
            ->columns(['default' => 1, 'lg' => 2])
            ->components([
                Group::make([
                    ToggleButtons::make('kind')
                        ->label(__('Kind'))
                        ->options([
                            ReactionKind::Word->value => __('Word'),
                            ReactionKind::Picture->value => __('Image'),
                        ])
                        ->default(ReactionKind::Word->value)
                        ->inline()
                        ->live()
                        ->required()
                        ->visibleOn('create'),

                    FileUpload::make('image')
                        ->label(__('Image'))
                        ->image()
                        ->acceptedFileTypes(SniffedType::withRawNames(['image/jpeg', 'image/png', 'image/gif', 'image/webp']))
                        ->maxSize(min(self::PICTURE_KILOBYTES, UploadLimit::kilobytes()))
                        ->rules(["dimensions:max_width={$maxDimension},max_height={$maxDimension}"])
                        ->storeFiles(false)
                        ->required(fn (string $operation): bool => $operation === 'create')
                        ->helperText(fn (string $operation): string => $operation === 'edit'
                            ? __('Upload a new image to replace the current one.')
                            : __('A square of about 320 pixels with a clear background works best. It is shown small, so a simple picture reads better. An animated image is shown still.'))
                        ->visible(self::whenKind(ReactionKind::Picture)),

                    TextInput::make('name')
                        ->label(fn (Get $get, ?SiteReaction $record): string => self::kind($get, $record) === ReactionKind::Picture ? __('Name') : __('Word'))
                        ->helperText(fn (Get $get, ?SiteReaction $record): string => self::kind($get, $record) === ReactionKind::Picture
                            ? __('Read out by screen readers, and shown when the pointer rests on the image.')
                            : __('Up to :max characters.', ['max' => self::WORD_LENGTH]))
                        ->required()
                        ->maxLength(fn (Get $get, ?SiteReaction $record): int => self::kind($get, $record) === ReactionKind::Picture ? self::PICTURE_NAME_LENGTH : self::WORD_LENGTH)
                        ->unique(ignoreRecord: true)
                        ->trim()
                        ->visible(self::whenKind(ReactionKind::Word, ReactionKind::Picture)),

                    ToggleButtons::make('color')
                        ->label(__('Color'))
                        ->options(array_combine(
                            array_column(ReactionColor::cases(), 'value'),
                            array_map(static fn (ReactionColor $color): HtmlString => new HtmlString('<span aria-hidden="true" style="display:inline-block;width:.875rem;height:.875rem;margin-inline-end:.375rem;border-radius:999px;vertical-align:-.125rem;background:'.$color->hex().'"></span>'.e($color->label())), ReactionColor::cases()),
                        ))
                        ->default(ReactionColor::Blue->value)
                        ->inline()
                        ->required()
                        ->visible(self::whenKind(ReactionKind::Word)),

                    Select::make('effect')
                        ->label(__('Effect when pressed'))
                        ->options(ReactionEffect::options())
                        ->default(ReactionEffect::Bounce->value)
                        ->selectablePlaceholder(false)
                        ->required()
                        ->helperText(__('Only the member who presses it sees the effect.')),

                    Toggle::make('is_enabled')
                        ->label(__('Members can choose it'))
                        ->default(true),
                ]),

                View::make('filament.resources.site-reactions.preview')
                    ->viewData([
                        'colors' => array_combine(
                            array_column(ReactionColor::cases(), 'value'),
                            array_map(static fn (ReactionColor $color): array => ['backgroundColor' => $color->hex(), 'color' => $color->textHex()], ReactionColor::cases()),
                        ),
                    ]),
            ]);
    }

    private static function kind(Get $get, ?SiteReaction $record): ?ReactionKind
    {
        if ($record !== null) {
            return $record->kind;
        }
        $kind = $get('kind');

        return $kind instanceof ReactionKind ? $kind : ReactionKind::tryFrom((string) $kind);
    }

    private static function whenKind(ReactionKind ...$kinds): \Closure
    {
        return fn (Get $get, ?SiteReaction $record): bool => in_array(self::kind($get, $record), $kinds, true);
    }
}
