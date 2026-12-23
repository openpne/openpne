<?php

declare(strict_types=1);

namespace App\Features\Profile\Serializers;

use App\Models\Profile;
use App\Services\CountryListService;
use App\Services\RegionListService;

/** The country and region lists of a profile item, in the shape every Modern form that offers one takes. */
final class ProfileOptionLists
{
    /** @return list<array{value: string, label: string}>|null null unless the item is answered with a country */
    public static function countries(Profile $profile, string $lang): ?array
    {
        return $profile->form_type === 'country_select'
            ? self::pairs(app(CountryListService::class)->getOptions($lang))
            : null;
    }

    /** @return list<array{country: string, options: list<array{value: string, label: string}>}>|null null unless the item is answered with a region */
    public static function regions(Profile $profile, string $lang): ?array
    {
        if ($profile->form_type !== 'region_select') {
            return null;
        }

        $options = app(RegionListService::class)->getOptions($profile->value_type, $lang);

        if (($profile->value_type ?? '') !== '' && $profile->value_type !== 'string') {
            /** @var array<string, string> $options */
            return [['country' => '', 'options' => self::pairs($options)]];
        }

        $groups = [];
        foreach ($options as $countryName => $regions) {
            $groups[] = ['country' => (string) $countryName, 'options' => self::pairs($regions)];
        }

        return $groups;
    }

    /**
     * @param  array<string, string>  $map
     * @return list<array{value: string, label: string}>
     */
    private static function pairs(array $map): array
    {
        $out = [];
        foreach ($map as $value => $label) {
            $out[] = ['value' => (string) $value, 'label' => (string) $label];
        }

        return $out;
    }
}
