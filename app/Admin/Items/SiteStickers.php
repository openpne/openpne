<?php

declare(strict_types=1);

namespace App\Admin\Items;

use App\Features\Stickers\Actions\DeleteSticker;
use App\Features\Stickers\Actions\SaveSiteSticker;
use App\Features\Stickers\PictureSticker;
use App\Http\Requests\Concerns\PostImageRules;
use App\Models\Sticker;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;

/** @extends ItemsScreen<Sticker> */
final class SiteStickers extends ItemsScreen
{
    protected static int $navigationSort = 19;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedPhoto;

    public function __construct(private readonly SaveSiteSticker $saveSticker, private readonly DeleteSticker $deleteSticker) {}

    public static function getNavigationGroup(): string
    {
        return __('Settings');
    }

    public static function getNavigationLabel(): string
    {
        return __('Picture sticker settings');
    }

    public static function itemLabel(): string
    {
        return __('Picture sticker');
    }

    public static function model(): string
    {
        return Sticker::class;
    }

    public static function formPage(): string
    {
        return 'sticker-form';
    }

    public function note(): string
    {
        return __('Members send these in talks and direct messages, chosen in this order. One that is switched off can no longer be chosen, but stays in the messages already sent.');
    }

    /** The site's own: a group's are its administrators' to manage, on the member pages. */
    public function query(): Builder
    {
        return Sticker::query()->whereNull('group_id')->with('file');
    }

    public function blank(string $tab): Model
    {
        return new Sticker(['name' => '', 'is_enabled' => true, 'sort_order' => $this->lastPlace()]);
    }

    protected function row(Model $item): ItemRow
    {
        return new ItemRow($item->name, enabled: $item->is_enabled, extra: ['picture' => $item->file?->thumbnailUrl(180, 180)]);
    }

    protected function values(Model $item): array
    {
        return [...$item->only(['name', 'is_enabled']), 'image' => null];
    }

    protected function formProps(Model $item): array
    {
        return ['picture' => $item->file?->thumbnailUrl(180, 180)];
    }

    public function rules(Model $item, array $values): array
    {
        return [
            'image' => [$item->exists ? 'nullable' : 'required', ...PostImageRules::imageRule()],
            'name' => ['required', 'string', 'max:'.PictureSticker::MAX_NAME],
            'is_enabled' => ['required', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['image' => __('Image'), 'name' => __('Name')];
    }

    public function save(Model $item, array $values, array $changed): void
    {
        $image = $values['image'] ?? null;
        ($this->saveSticker)($item, Arr::except($values, ['image']), $image instanceof UploadedFile ? $image : null);
    }

    public function delete(Model $item): void
    {
        ($this->deleteSticker)($item);
    }

    protected function deleteNote(): string
    {
        return __('Messages already sent as it show its name instead. To keep them as they are, switch it off instead.');
    }
}
