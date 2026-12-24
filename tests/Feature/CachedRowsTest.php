<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use App\Models\Member;
use App\Services\GadgetService;
use App\Services\NavigationService;
use App\Services\SnsSettingService;
use App\Services\TermService;
use App\Support\CachedRows;
use App\Support\SnsSettingKey;
use Closure;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CachedRowsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_rows_are_read_until_they_are_cached_and_not_after(): void
    {
        $reads = 0;
        $read = function () use (&$reads): array {
            $reads++;

            return ['a' => 'stored'];
        };

        $this->assertSame(['a' => 'stored'], CachedRows::remember('rows', 60, $read));
        $this->assertSame(2, $reads);
        $this->assertSame(['a' => 'stored'], CachedRows::remember('rows', 60, $read));
        $this->assertSame(2, $reads);
        $this->assertSame(['a' => 'stored'], Cache::get('rows'));
    }

    public function test_empty_rows_are_cached_too(): void
    {
        $reads = 0;
        $read = function () use (&$reads): array {
            $reads++;

            return [];
        };

        CachedRows::remember('rows', 60, $read);
        CachedRows::remember('rows', 60, $read);

        $this->assertSame(2, $reads);
    }

    /** @return array<string, array{string, Closure(): void, Closure(): mixed, mixed}> */
    public static function readers(): array
    {
        return [
            'a setting' => [
                'sns_settings',
                static fn () => DB::table('sns_settings')->upsert([['key' => 'sns_name', 'value' => 'Saved']], ['key'], ['value']),
                static fn () => (new SnsSettingService)->get(SnsSettingKey::SnsName),
                'Saved',
            ],
            'the home notice' => [
                'sns_settings',
                static fn () => DB::table('sns_settings')->upsert([['key' => SnsSettingKey::HomeNotice->value, 'value' => 'Saved']], ['key'], ['value']),
                static fn () => (new SnsSettingService)->get(SnsSettingKey::HomeNotice),
                'Saved',
            ],
            'a term' => [
                'term_overrides',
                static fn () => DB::table('term_overrides')->insert(['locale' => 'en', 'name' => 'friend', 'value' => 'saved']),
                static fn () => (new TermService)->getTerms('en')['friend'],
                'saved',
            ],
            'the menus' => [
                'navigations',
                static fn () => DB::table('navigations')->insert(['type' => 'secure_global', 'uri' => 'https://saved.example/', 'sort_order' => 999]),
                static fn () => array_last(app(NavigationService::class)->visibleEntries('secure_global', 'en'))['href'] ?? null,
                'https://saved.example/',
            ],
            'the gadgets' => [
                'gadgets',
                static fn () => DB::table('gadgets')->insert(['context' => 'home', 'zone' => 'top', 'name' => 'informationBox', 'sort_order' => 999]),
                static fn () => array_last(app(GadgetService::class)->zones('home', null, new Member)['top'])['name'] ?? null,
                'informationBox',
            ],
            'a mail template' => [
                'mail_templates',
                static fn () => DB::table('mail_templates')->insert(['key' => MailTemplate::DirectMessageReceived->value, 'is_enabled' => false]),
                static fn () => app(MailTemplateService::class)->isEnabled(MailTemplate::DirectMessageReceived),
                false,
            ],
        ];
    }

    /**
     * @param  Closure(): void  $save
     * @param  Closure(): mixed  $read
     */
    #[DataProvider('readers')]
    public function test_a_save_that_lands_while_the_rows_are_read_is_seen_by_the_next_reader(string $table, Closure $save, Closure $read, mixed $saved): void
    {
        Cache::memo()->flush();
        $landed = false;
        DB::listen(function ($query) use ($table, $save, &$landed): void {
            if (! $landed && preg_match('/^select .* from [`"]'.$table.'[`"]/', $query->sql) === 1) {
                $landed = true;
                $save();
                // What the save clears, before the reader has written its entry.
                Cache::flush();
            }
        });

        $read();

        $this->assertTrue($landed);
        $this->app->forgetScopedInstances();
        $this->assertSame($saved, $read());
    }

    public function test_a_save_that_lands_just_before_the_entry_is_written_is_seen(): void
    {
        $name = static fn (): mixed => (new SnsSettingService)->get(SnsSettingKey::SnsName);
        $this->saveBeforeWriting('sns_settings', SnsSettingKey::SnsName, 'Saved');

        $this->assertSame('Saved', $name());
        $this->app->forgetScopedInstances();
        $this->assertSame('Saved', $name());
    }

    public function test_the_version_of_the_custom_css_follows_a_save_that_lands_just_before_it_is_written(): void
    {
        $version = static fn (): ?string => (new SnsSettingService)->customCssVersion();
        (new SnsSettingService)->put(SnsSettingKey::CustomCss, 'body { color: red }');
        $this->saveBeforeWriting('sns_settings:customizing_css_version', SnsSettingKey::CustomCss, 'body { color: blue }');

        $old = $version();
        $this->app->forgetScopedInstances();
        $this->assertNotNull($version());
        $this->assertNotSame($old, $version());
    }

    public function test_a_cache_that_refuses_the_write_costs_no_second_read(): void
    {
        config(['cache.default' => 'null']);
        $reads = 0;

        $this->assertSame(['a'], CachedRows::remember('rows', 60, function () use (&$reads): array {
            $reads++;

            return ['a'];
        }));
        $this->assertSame(1, $reads);
    }

    private function saveBeforeWriting(string $cacheKey, SnsSettingKey $key, string $value): void
    {
        Cache::memo()->flush();
        $landed = false;
        Event::listen(WritingKey::class, function (WritingKey $event) use ($cacheKey, $key, $value, &$landed): void {
            if (! $landed && $event->key === $cacheKey) {
                $landed = true;
                DB::table('sns_settings')->upsert([['key' => $key->value, 'value' => $value]], ['key'], ['value']);
                Cache::flush();
            }
        });
    }
}
