<?php

declare(strict_types=1);

namespace App\Admin\Items;

use App\Features\Reactions\Actions\DeleteSiteReaction;
use App\Features\Reactions\Actions\SaveSiteReaction;
use App\Features\Reactions\ReactionColor;
use App\Features\Reactions\ReactionEffect;
use App\Features\Reactions\ReactionKind;
use App\Http\Requests\Concerns\PostImageRules;
use App\Models\SiteReaction;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/**
 * An emoji's own row offers only its effect and its switch: its face is the emoji.
 *
 * @extends ItemsScreen<SiteReaction>
 */
final class SiteReactions extends ItemsScreen
{
    /** What still fits a phone's row beside other chips. */
    private const WORD_LENGTH = 12;

    private const PICTURE_NAME_LENGTH = 20;

    private const PICTURE_KILOBYTES = 1024;

    protected static int $navigationSort = 17;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedFaceSmile;

    public function __construct(private readonly SaveSiteReaction $saveReaction, private readonly DeleteSiteReaction $deleteReaction) {}

    public static function getNavigationGroup(): string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Reaction settings');
    }

    public static function itemLabel(): string
    {
        return __('Reaction');
    }

    public static function model(): string
    {
        return SiteReaction::class;
    }

    public static function formPage(): string
    {
        return 'reaction-form';
    }

    public function note(): string
    {
        return __('Members choose from these in this order. One that is switched off can no longer be chosen, but stays where it was given.');
    }

    public function query(): Builder
    {
        return SiteReaction::query()->with('file');
    }

    public function blank(string $tab): Model
    {
        return new SiteReaction([
            'kind' => ReactionKind::Word,
            'name' => '',
            'color' => ReactionColor::Blue,
            'effect' => ReactionEffect::Bounce,
            'is_enabled' => true,
            'sort_order' => $this->lastPlace(),
        ]);
    }

    protected function row(Model $item): ItemRow
    {
        return new ItemRow(
            $item->name,
            lines: [$item->effect->label()],
            enabled: $item->is_enabled,
            deletable: $this->deletable($item),
            extra: ['reaction' => ['emoji' => $item->token(), 'face' => $item->face(), 'effect' => $item->effect->value]],
        );
    }

    protected function values(Model $item): array
    {
        return [
            ...($item->exists ? [] : ['kind' => $item->kind->value]),
            ...($item->kind === ReactionKind::Emoji ? [] : ['name' => $item->name]),
            ...($item->kind === ReactionKind::Word ? ['color' => $item->color?->value ?? ReactionColor::Blue->value] : []),
            ...($item->exists && $item->kind !== ReactionKind::Picture ? [] : ['image' => null]),
            'effect' => $item->effect->value,
            'is_enabled' => $item->is_enabled,
        ];
    }

    protected function formProps(Model $item): array
    {
        return [
            'kind' => $item->exists ? $item->kind->value : null,
            'emoji' => $item->kind === ReactionKind::Emoji ? $item->name : null,
            'picture' => $item->exists ? ($item->face()['imageUrl'] ?? null) : null,
            'wordLength' => self::WORD_LENGTH,
            'colors' => array_map(static fn (ReactionColor $color): array => [
                'value' => $color->value,
                'label' => $color->label(),
                'color' => $color->hex(),
                'textColor' => $color->textHex(),
            ], ReactionColor::cases()),
            'effects' => array_map(static fn (ReactionEffect $effect): array => ['value' => $effect->value, 'label' => $effect->label()], ReactionEffect::cases()),
        ];
    }

    public function rules(Model $item, array $values): array
    {
        $kind = $item->exists ? $item->kind : ReactionKind::tryFrom(is_string($values['kind']) ? $values['kind'] : '');
        $isPicture = $kind === ReactionKind::Picture;

        return [
            ...($item->exists ? [] : ['kind' => ['required', 'string', Rule::in([ReactionKind::Word->value, ReactionKind::Picture->value])]]),
            ...($kind === ReactionKind::Emoji ? [] : ['name' => [
                'required',
                'string',
                'max:'.($isPicture ? self::PICTURE_NAME_LENGTH : self::WORD_LENGTH),
                Rule::unique(SiteReaction::class, 'name')->ignore($item),
            ]]),
            ...($kind === ReactionKind::Word ? ['color' => ['required', Rule::enum(ReactionColor::class)]] : []),
            ...($isPicture ? ['image' => [$item->exists ? 'nullable' : 'required', ...PostImageRules::imageRule(), 'max:'.self::PICTURE_KILOBYTES]] : []),
            'effect' => ['required', Rule::enum(ReactionEffect::class)],
            'is_enabled' => ['required', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return [
            'kind' => __('Kind'),
            'image' => __('Image'),
            'name' => __('Name'),
            'color' => __('Color'),
            'effect' => __('Effect when pressed'),
        ];
    }

    public function save(Model $item, array $values, array $changed): void
    {
        $image = $values['image'] ?? null;
        if (($values['kind'] ?? null) === ReactionKind::Picture->value) {
            $item->color = null;
        }
        ($this->saveReaction)($item, Arr::except($values, ['image']), $image instanceof UploadedFile ? $image : null);
    }

    public function deletable(Model $item): bool
    {
        return $item->kind !== ReactionKind::Emoji;
    }

    /** With the File and what was given. */
    public function delete(Model $item): void
    {
        ($this->deleteReaction)($item);
    }

    protected function deleteNote(): string
    {
        return __('It is also taken away from everything members gave it to. To keep those, switch it off instead.');
    }
}
