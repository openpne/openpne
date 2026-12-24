<?php

declare(strict_types=1);

namespace App\Admin\Items;

use App\Admin\ClassicAppearance;
use App\Admin\Settings\Screens\BannerSettings;
use App\Features\Banner\Actions\DeleteBannerImage;
use App\Features\Banner\Actions\StoreBannerImage;
use App\Features\Banner\Actions\UpdateBannerImage;
use App\Http\Requests\Concerns\PostImageRules;
use App\Models\Banner;
use App\Models\BannerImage;
use App\Rules\MaxBytes;
use App\Support\OperatorLink;
use App\Support\SurfaceResolver;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The images a banner can show; which shows where is chosen on {@see BannerSettings}.
 *
 * @extends ItemsScreen<BannerImage>
 */
final class BannerImages extends ItemsScreen
{
    use ClassicAppearance;

    public const bool ORDERED = false;

    protected static int $navigationSort = 5;

    protected static Heroicon $navigationIcon = Heroicon::OutlinedPhoto;

    public static function getNavigationLabel(): string
    {
        return __('Banner images');
    }

    public static function itemLabel(): string
    {
        return __('Banner image');
    }

    public static function model(): string
    {
        return BannerImage::class;
    }

    public static function formPage(): string
    {
        return 'banner-image-form';
    }

    public function note(): string
    {
        return SurfaceResolver::coexists()
            ? __('Add and edit banner images here. Choose where each one appears on the Banner page. Banners appear only on the Classic screens and do not reach phones: every phone visitor gets the Modern screens.')
            : __('Add and edit banner images here. Choose where each one appears on the Banner page.');
    }

    public function links(): array
    {
        return [BannerSettings::class];
    }

    public function query(): Builder
    {
        return BannerImage::query()->with(['file', 'banners']);
    }

    protected function row(Model $item): ItemRow
    {
        return new ItemRow(
            self::name($item),
            lines: [$item->dimensionsLabel(), $item->url],
            marks: $item->banners->map(static fn (Banner $banner): string => BannerSettings::placementLabel($banner->name))->all(),
            extra: ['banner' => self::imageUrl($item)],
        );
    }

    protected function values(Model $item): array
    {
        return ['image' => null, 'url' => $item->url ?? '', 'name' => $item->name ?? ''];
    }

    protected function formProps(Model $item): array
    {
        return ['image' => self::imageUrl($item), 'dimensions' => $item->dimensionsLabel()];
    }

    public function rules(Model $item, array $values): array
    {
        return [
            'image' => $item->exists ? PostImageRules::single() : ['required', ...PostImageRules::imageRule()],
            'url' => ['nullable', 'string', OperatorLink::rule(), new MaxBytes(65535)],
            'name' => ['nullable', 'string', 'max:64'],
        ];
    }

    public function attributes(): array
    {
        return ['image' => __('Image'), 'url' => __('Link URL'), 'name' => __('Label')];
    }

    public function save(Model $item, array $values, array $changed): void
    {
        if ($item->exists) {
            app(UpdateBannerImage::class)($item, $values['url'], $values['name'], null, $values['image']);

            return;
        }

        $stored = app(StoreBannerImage::class)($values['image'], $values['url'], $values['name']);
        // The controller goes on with the item it passed.
        $item->setRawAttributes($stored->getAttributes(), sync: true);
        $item->exists = true;
    }

    public function delete(Model $item): void
    {
        app(DeleteBannerImage::class)($item);
    }

    private static function name(BannerImage $image): string
    {
        return (string) $image->name !== '' ? $image->name : '#'.$image->getKey();
    }

    private static function imageUrl(BannerImage $image): ?string
    {
        return $image->file === null ? null : route('banner.image', $image->file->name);
    }
}
