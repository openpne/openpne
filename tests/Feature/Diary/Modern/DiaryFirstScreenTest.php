<?php

declare(strict_types=1);

namespace Tests\Feature\Diary\Modern;

use App\Features\Diary\Actions\CreateDiary;
use App\Features\Diary\Data\DiaryFormData;
use App\LinkCard\LinkUrl;
use App\Models\Diary;
use App\Models\LinkCard;
use App\Models\Member;
use App\Support\BodyFormat;
use App\Support\LinkCardStatus;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** That it stands where React's page then stands is for tests/e2e/first-screen.spec.ts. */
class DiaryFirstScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['openpne.surface_mode' => 'modern_default']);
        $this->withoutVite();
    }

    /** @param  array<string, mixed>  $with */
    private function diary(array $with): Diary
    {
        return Diary::factory()->create($with);
    }

    /** What the document shows before the scripts, or null when it is left to them. */
    private function firstScreen(Diary $diary, string $query = '', ?Member $reader = null): ?string
    {
        $html = $this->actingAs($reader ?? Member::factory()->create())->get("/diary/{$diary->getKey()}{$query}")->assertOk()->getContent();

        return self::within((string) $html);
    }

    private static function within(string $html): ?string
    {
        self::assertSame(1, preg_match('~<div id="app">(.*)<div id="did-not-load"~s', $html, $found));

        return str_contains($found[1], 'data-first-screen') ? $found[1] : null;
    }

    public function test_what_a_member_wrote_is_text(): void
    {
        $eve = Member::factory()->create(['name' => '<b>Eve</b>']);
        $screen = (string) $this->firstScreen($this->diary(['member_id' => $eve->getKey(), 'title' => '<i>Hills</i>', 'body' => "One\n<script>alert(1)</script> https://example.com/?a=1&b=\"><img src=x>"]));

        foreach (['<b>', '<i>', '<script>alert', '<img src=x', '<br'] as $raw) {
            $this->assertStringNotContainsString($raw, $screen);
        }
        foreach (['&lt;b&gt;Eve&lt;/b&gt;', '&lt;i&gt;Hills&lt;/i&gt;', '&lt;script&gt;alert(1)', 'class="break-all text-link underline" href="https://example.com/?a=1&amp;b="'] as $shown) {
            $this->assertStringContainsString($shown, $screen);
        }
    }

    public function test_a_decorated_text_goes_through_the_sanitizer(): void
    {
        $screen = (string) $this->firstScreen($this->diary(['format' => BodyFormat::Markdown, 'body' => "**Up** <img src=x onerror=alert(1)>\n\n[here](javascript:alert(2))"]));

        $this->assertStringContainsString('<strong>Up</strong>', $screen);
        $this->assertStringNotContainsString('<img src=x', $screen);
        $this->assertStringNotContainsString('href="javascript:', $screen);
    }

    public function test_a_text_with_a_card_in_it_is_drawn_down_to_the_card(): void
    {
        $this->setSnsSetting(SnsSettingKey::LinkCardEnabled, true);
        $url = 'https://hills.example/';
        LinkCard::create(['url_hash' => LinkUrl::hash($url), 'url' => $url, 'title' => 'The hills', 'status' => LinkCardStatus::Ok, 'fetched_at' => now(), 'expires_at' => now()->addWeek()]);
        $body = 'Before.'.str_repeat(' A good day.', 60)."\n\n{$url}\n\nAfter.";
        $diary = app(CreateDiary::class)(Member::factory()->create(), new DiaryFormData('Up', $body, Visibility::Members));

        $screen = (string) $this->firstScreen($diary);
        $this->assertStringContainsString('Before.', $screen);
        $this->assertStringNotContainsString('hills.example', $screen);
        $this->assertStringNotContainsString('After.', $screen);
    }

    public function test_the_mark_of_an_ai_author_is_there(): void
    {
        $screen = (string) $this->firstScreen($this->diary(['member_id' => Member::factory()->aiAccount()->create()->getKey()]));

        $this->assertSame(2, preg_match_all('~<span[^>]*>'.__('AI').'</span>~', $screen));
    }

    public function test_an_address_with_a_query_and_a_guest_are_left_to_the_scripts(): void
    {
        $this->setSnsSetting(SnsSettingKey::DiaryAllowWebPublic, true);
        $diary = $this->diary(['visibility' => Visibility::Open]);
        $guest = $this->get("/diary/{$diary->getKey()}")->assertOk();

        $this->assertNull(self::within((string) $guest->getContent()));
        $this->assertNull($this->firstScreen($diary, '?page=1'));
        $this->assertNotNull($this->firstScreen($diary));
    }
}
