<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\OperatorContent;
use App\Support\OperatorCss;
use App\Support\SettingGroup;
use App\Support\SnsSettingKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Overrides are cached in tiers (the keys below) so the per-request hot path never deserializes the
 * design blobs, the custom CSS body, the Modern inserts, the login message or the home notice. Every read and every
 * forget goes through the memoized store, or a forget would leave this request answering from
 * before it (docs/internals/runtime.md, "Cache reads").
 */
class SnsSettingService
{
    /** Identity / auth / gadget-layout keys — the hot path (sns_name(), CAPTCHA, …). */
    private const CORE_CACHE_KEY = 'sns_settings';

    /** Classic-render design keys (HTML insertion slots + footer); read only while rendering Classic. */
    private const DESIGN_CACHE_KEY = 'sns_settings:design';

    /** The Modern `<head>` / body-end inserts, TEXT-sized and so kept out of the core map read on every request. */
    private const MODERN_INSERT_CACHE_KEY = 'sns_settings:modern_insert';

    /** The custom CSS document body, isolated so it never enters a shared map (read only by the endpoint). */
    private const CSS_CACHE_KEY = 'sns_settings:customizing_css';

    /** The version of the custom CSS as served, cached apart from the body so a Classic render never loads it. */
    private const CSS_VERSION_CACHE_KEY = 'sns_settings:customizing_css_version';

    /** The login screen message; read only while rendering the login screen. */
    private const LOGIN_SCREEN_CACHE_KEY = 'sns_settings:login_screen';

    /** The Modern home notice body; read only while rendering the Modern home. */
    private const HOME_NOTICE_CACHE_KEY = 'sns_settings:home_notice';

    private const CACHE_TTL = 3600;

    /** Resolved value for a key: the stored override, or the key default when no row exists. */
    public function get(SnsSettingKey $key): mixed
    {
        if ($key === SnsSettingKey::CustomCss) {
            return $key->decode($this->customCss());
        }
        if ($key === SnsSettingKey::HomeNotice) {
            return $key->decode($this->homeNotice());
        }

        $map = match ($key->group()) {
            SettingGroup::Design => $this->designOverrides(),
            SettingGroup::LoginScreen => $this->groupOverrides(self::LOGIN_SCREEN_CACHE_KEY, SettingGroup::LoginScreen),
            SettingGroup::ModernInsert => $this->groupOverrides(self::MODERN_INSERT_CACHE_KEY, SettingGroup::ModernInsert),
            default => $this->coreOverrides(),
        };

        return $key->decode($map[$key->value] ?? null);
    }

    /**
     * The version of the custom CSS as the endpoint serves it, or null when none is set: what the layout reads to
     * decide whether to emit the <link>, and with which URL. The settings that change what is served from the same
     * stored CSS are kept beside it, since a change to them clears no cache.
     */
    public function customCssVersion(): ?string
    {
        $servedUnder = [OperatorContent::rawHtml(), (string) config('app.url')];
        $cached = Cache::memo()->get(self::CSS_VERSION_CACHE_KEY);

        if (! is_array($cached) || $cached['servedUnder'] !== $servedUnder) {
            $css = $this->customCss();
            $cached = ['servedUnder' => $servedUnder, 'version' => $css === '' ? null : OperatorCss::version(OperatorCss::served($css))];
            Cache::memo()->put(self::CSS_VERSION_CACHE_KEY, $cached, self::CACHE_TTL);
        }

        return $cached['version'];
    }

    /** The stored string for a key straight from the table, or null when no row exists; no cache tier is read. */
    public function stored(SnsSettingKey $key): ?string
    {
        $value = DB::table('sns_settings')->where('key', $key->value)->value('value');

        return $value === null ? null : (string) $value;
    }

    /** Writes one key in a single statement, so two first writes on a site with no row cannot collide on the key. */
    public function put(SnsSettingKey $key, mixed $value): void
    {
        DB::table('sns_settings')->upsert([['key' => $key->value, 'value' => $key->encode($value)]], ['key'], ['value']);

        $this->clearCache();
    }

    /**
     * Writes one key only while its stored string is still $expected (null = no row), and returns false,
     * writing nothing, once another writer has changed it. $value must not encode to $expected: MySQL counts an UPDATE that changes nothing as 0 rows, so that call returns false.
     */
    public function putIfUnchanged(SnsSettingKey $key, ?string $expected, mixed $value): bool
    {
        $encoded = $key->encode($value);
        $written = $expected === null
            ? DB::table('sns_settings')->insertOrIgnore(['key' => $key->value, 'value' => $encoded])
            : DB::table('sns_settings')->where('key', $key->value)->where('value', $expected)->update(['value' => $encoded]);

        if ($written !== 1) {
            return false;
        }

        $this->clearCache();

        return true;
    }

    /** Drop every cached tier. Call after persisting changes from an admin page. */
    public function clearCache(): void
    {
        Cache::memo()->forget(self::CORE_CACHE_KEY);
        Cache::memo()->forget(self::DESIGN_CACHE_KEY);
        Cache::memo()->forget(self::MODERN_INSERT_CACHE_KEY);
        // The body first: the version is made from it, so the other order would let a request make one from the old body.
        Cache::memo()->forget(self::CSS_CACHE_KEY);
        Cache::memo()->forget(self::CSS_VERSION_CACHE_KEY);
        Cache::memo()->forget(self::LOGIN_SCREEN_CACHE_KEY);
        Cache::memo()->forget(self::HOME_NOTICE_CACHE_KEY);
    }

    /**
     * Stored overrides for the hot-path keys, keyed by setting key. Guards against the table not
     * existing yet so a pre-migrate / console boot resolves to defaults instead of throwing.
     *
     * @return array<string, string>
     */
    private function coreOverrides(): array
    {
        return Cache::memo()->remember(self::CORE_CACHE_KEY, self::CACHE_TTL, function (): array {
            if (! Schema::hasTable('sns_settings')) {
                return [];
            }

            return DB::table('sns_settings')
                ->whereNotIn('key', $this->isolatedKeyValues())
                ->pluck('value', 'key')
                ->all();
        });
    }

    /**
     * Stored overrides for the Classic-render design keys (HTML insertion + footer), excluding the
     * custom CSS document which is served separately.
     *
     * @return array<string, string>
     */
    private function designOverrides(): array
    {
        return Cache::memo()->remember(self::DESIGN_CACHE_KEY, self::CACHE_TTL, function (): array {
            if (! Schema::hasTable('sns_settings')) {
                return [];
            }

            return DB::table('sns_settings')
                ->whereIn('key', $this->classicRenderKeyValues())
                ->pluck('value', 'key')
                ->all();
        });
    }

    /**
     * Stored overrides for a group cached as a tier of its own.
     *
     * @return array<string, string>
     */
    private function groupOverrides(string $cacheKey, SettingGroup $group): array
    {
        return Cache::memo()->remember($cacheKey, self::CACHE_TTL, function () use ($group): array {
            if (! Schema::hasTable('sns_settings')) {
                return [];
            }

            return DB::table('sns_settings')
                ->whereIn('key', self::keyValues($group))
                ->pluck('value', 'key')
                ->all();
        });
    }

    /** The stored custom CSS body, or '' when unset; read by the CSS endpoint, the admin form, and customCssVersion() when its cache is empty. */
    private function customCss(): string
    {
        return Cache::memo()->remember(self::CSS_CACHE_KEY, self::CACHE_TTL, function (): string {
            if (! Schema::hasTable('sns_settings')) {
                return '';
            }

            return (string) DB::table('sns_settings')
                ->where('key', SnsSettingKey::CustomCss->value)
                ->value('value');
        });
    }

    private function homeNotice(): string
    {
        return Cache::memo()->remember(self::HOME_NOTICE_CACHE_KEY, self::CACHE_TTL, function (): string {
            if (! Schema::hasTable('sns_settings')) {
                return '';
            }

            return (string) DB::table('sns_settings')
                ->where('key', SnsSettingKey::HomeNotice->value)
                ->value('value');
        });
    }

    /** @return list<string> stored names of every key held in a tier of its own, so the core map excludes them. */
    private function isolatedKeyValues(): array
    {
        return [
            ...self::keyValues(SettingGroup::Design),
            ...self::keyValues(SettingGroup::LoginScreen),
            ...self::keyValues(SettingGroup::ModernInsert),
            SnsSettingKey::HomeNotice->value,
        ];
    }

    /** @return list<string> design keys read at Classic render time (design minus the CSS document). */
    private function classicRenderKeyValues(): array
    {
        return array_values(array_filter(
            self::keyValues(SettingGroup::Design),
            static fn (string $value): bool => $value !== SnsSettingKey::CustomCss->value,
        ));
    }

    /** @return list<string> */
    private static function keyValues(SettingGroup $group): array
    {
        return array_map(
            static fn (SnsSettingKey $key): string => $key->value,
            SnsSettingKey::inGroup($group),
        );
    }
}
