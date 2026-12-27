<?php

declare(strict_types=1);

namespace App\Features\Profile;

use App\Models\Profile;
use App\Services\SnsSettingService;
use App\Support\SnsSettingKey;
use Illuminate\Support\Collection;

/** What administrators change of what members entered (docs/internals/member-profile.md, "Edits by an administrator"). */
final class AdministratorEdits
{
    public static function allowed(): bool
    {
        return (bool) app(SnsSettingService::class)->get(SnsSettingKey::AdministratorsEditMembers);
    }

    /**
     * What a notification row and the operation history keep of an edit: the names of the items, never what they held.
     *
     * @param  Collection<int, Profile>  $profiles
     * @return array{nickname: bool, fields: list<array{ja_JP: string, en: string}>}
     */
    public static function describe(bool $nickname, Collection $profiles): array
    {
        return [
            'nickname' => $nickname,
            'fields' => $profiles->map(static fn (Profile $profile): array => [
                'ja_JP' => $profile->getCaption('ja_JP'), 'en' => $profile->getCaption('en'),
            ])->values()->all(),
        ];
    }

    /** @param  array<string, mixed>  $described  as describe() wrote it */
    public static function names(array $described): string
    {
        $lang = Profile::translationLang();
        $names = array_map(static fn (mixed $field): string => (string) ($field[$lang] ?? ''), (array) ($described['fields'] ?? []));

        return implode(__(', '), array_filter([($described['nickname'] ?? false) ? __('%nickname%') : '', ...$names], static fn (string $name): bool => $name !== ''));
    }
}
