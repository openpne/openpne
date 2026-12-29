<?php

declare(strict_types=1);

namespace App\Admin\Settings\Screens;

use App\Admin\ClassicAppearance;
use App\Admin\Items\BannerImages;
use App\Admin\Settings\FormScreen;
use App\Features\AdminOperations\SettingsSnapshot;
use App\Models\Banner;
use App\Models\BannerImage;
use App\Models\Member;
use App\Support\OperatorContent;
use Closure;
use Illuminate\Support\Facades\DB;

/** A text in place of the images is `html` or `markdown`, following {@see OperatorContent::rawHtml()}; the other keeps what is stored. */
final class BannerSettings extends FormScreen
{
    use ClassicAppearance;

    /** OpenPNE 3 PC banner placements: top (#topBanner) and side (the sideBanner gadget), by login state. */
    private const array PLACEMENTS = ['top_before', 'top_after', 'side_before', 'side_after'];

    protected static int $navigationSort = 4;

    public static function getNavigationLabel(): string
    {
        return __('Banner');
    }

    public static function placementLabel(string $name): string
    {
        return match ($name) {
            'top_before' => __('Top banner (before login)'),
            'top_after' => __('Top banner (after login)'),
            'side_before' => __('Side banner (before login)'),
            'side_after' => __('Side banner (after login)'),
            default => $name,
        };
    }

    public function links(): array
    {
        return [BannerImages::class];
    }

    public function places(): array
    {
        return array_map(static fn (string $name): array => [
            'label' => self::placementLabel($name),
            'url' => self::getUrl().'#'.$name,
            'words' => '',
        ], self::PLACEMENTS);
    }

    public function component(): string
    {
        return 'banner-settings';
    }

    public function toProps(): array
    {
        $raw = OperatorContent::rawHtml();
        $banners = Banner::whereIn('name', self::PLACEMENTS)->with('images')->get()->keyBy('name');

        return [
            ...$this->head(),
            'raw' => $raw,
            'images' => self::images(),
            'placements' => array_map(static function (string $name) use ($banners, $raw): array {
                $banner = $banners->get($name);
                $chosen = $banner?->images->modelKeys() ?? [];
                sort($chosen);

                return [
                    'name' => $name,
                    'label' => self::placementLabel($name),
                    'mode' => $banner?->is_use_html ? 'html' : 'images',
                    'images' => $chosen,
                    'text' => (string) ($raw ? $banner?->html : $banner?->markdown),
                    'previousHtml' => $raw ? '' : (string) $banner?->html,
                ];
            }, self::PLACEMENTS),
        ];
    }

    public function rules(): array
    {
        $rules = [];
        foreach (self::PLACEMENTS as $name) {
            $rules["{$name}_mode"] = ['sometimes', 'required', 'string', 'in:images,html'];
            $rules["{$name}_images"] = ['sometimes', 'present', 'array', 'max:1000'];
            $rules["{$name}_images.*"] = ['integer'];
            $rules[self::textField($name)] = ['sometimes', 'present', 'string', static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strlen($value) > 65535) {
                    $fail(__('The :label value is too large.', ['label' => self::textLabel()]));
                }
            }];
        }

        return $rules;
    }

    public function attributes(): array
    {
        $names = [];
        foreach (self::PLACEMENTS as $name) {
            $names["{$name}_mode"] = __('Display mode');
            $names["{$name}_images"] = __('Images shown here');
            $names[self::textField($name)] = self::textLabel();
        }

        return $names;
    }

    public function save(array $values, Member $actor): void
    {
        $before = SettingsSnapshot::of($this->storedValues(...));

        // Before the transaction: in it, a row another save has inserted since would not be seen (MySQL).
        $touched = array_values(array_filter(self::PLACEMENTS, static fn (string $name): bool => array_intersect_key($values, array_flip(["{$name}_mode", "{$name}_images", self::textField($name)])) !== []));
        foreach ($touched as $name) {
            Banner::firstOrCreate(['name' => $name]);
        }

        DB::transaction(static function () use ($values, $touched): void {
            // Locked first, so that the images are read as the save before this one left them.
            foreach (Banner::whereIn('name', $touched)->orderBy('id')->lockForUpdate()->get() as $banner) {
                $name = $banner->name;
                $changes = array_filter([
                    'is_use_html' => isset($values["{$name}_mode"]) ? $values["{$name}_mode"] === 'html' : null,
                    // An emptied Markdown is stored as '': NULL reads as "not converted yet" (App\Support\OperatorContentConversion).
                    OperatorContent::rawHtml() ? 'html' : 'markdown' => $values[self::textField($name)] ?? null,
                ], static fn (mixed $value): bool => $value !== null);
                $banner->update($changes);
                $images = $values["{$name}_images"] ?? null;
                if ($images !== null) {
                    // One deleted since the page was opened is left out, or its row would break the foreign key.
                    $banner->images()->sync(BannerImage::whereKey(array_map(intval(...), $images))->lockForUpdate()->pluck('id')->all());
                }
            }
        }, attempts: 3);

        $before->record(self::class, $actor);
    }

    /** @return list<array{id: int, name: string, url: ?string, dimensions: ?string}> every image there is to choose from */
    private static function images(): array
    {
        return BannerImage::with('file')->orderBy('id')->get()->map(static fn (BannerImage $image): array => [
            'id' => (int) $image->getKey(),
            'name' => (string) $image->name !== '' ? $image->name : '#'.$image->getKey(),
            'url' => $image->file === null ? null : route('banner.image', $image->file->name),
            'dimensions' => $image->dimensionsLabel(),
        ])->values()->all();
    }

    /** @return array<string, string> */
    private function storedValues(): array
    {
        return Banner::whereIn('name', self::PLACEMENTS)->with('images')->get()
            ->mapWithKeys(static fn (Banner $banner): array => [$banner->name => json_encode([
                (bool) $banner->is_use_html, $banner->html, $banner->markdown, $banner->images->modelKeys(),
            ], JSON_THROW_ON_ERROR)])
            ->all();
    }

    /** Named by what it stores, so a page opened before raw HTML was switched does not put the one in the place of the other. */
    private static function textField(string $name): string
    {
        return $name.(OperatorContent::rawHtml() ? '_html' : '_markdown');
    }

    private static function textLabel(): string
    {
        return OperatorContent::rawHtml() ? __('HTML') : __('Banner text');
    }
}
