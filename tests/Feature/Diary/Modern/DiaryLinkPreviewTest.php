<?php

namespace Tests\Feature\Diary\Modern;

use App\Models\Diary;
use App\Models\Member;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use DOMDocument;
use DOMElement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** docs/internals/modern-frame.md, "A link pasted elsewhere". */
class DiaryLinkPreviewTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['openpne.surface_mode' => 'modern_only']);
        $this->setSnsSetting(SnsSettingKey::SnsName, 'Our town');
    }

    public function test_a_web_public_entry_is_named_with_the_site_and_its_icon(): void
    {
        $diary = $this->diary(Visibility::Open, 'Herons & "friends"');

        $tags = $this->tags($this->get("/diary/{$diary->getKey()}")->assertOk());

        $this->assertSame([
            'og:site_name' => 'Our town',
            'og:type' => 'website',
            'og:title' => 'Herons & "friends"',
            'og:image' => app_icon_url(512),
            'twitter:card' => 'summary',
        ], $tags);
        $this->assertStringStartsWith('http', $tags['og:image']);
        $this->get($tags['og:image'])->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_an_entry_without_a_title_is_named_by_its_opening(): void
    {
        $diary = $this->diary(Visibility::Open, '');
        $diary->update(['body' => 'The herons are back.']);

        $this->assertSame('The herons are back.', $this->tags($this->get("/diary/{$diary->getKey()}"))['og:title']);
    }

    public function test_a_closed_entry_and_a_missing_one_give_a_guest_the_same_tags_as_the_login_page(): void
    {
        $closed = [
            $this->diary(Visibility::Members, 'Members entry'),
            $this->diary(Visibility::Friends, 'Friends entry'),
            $this->diary(Visibility::Private, 'Private entry'),
        ];
        $login = $this->tags($this->get('/login'));
        $this->assertSame('Our town', $login['og:title']);

        foreach ([...array_map(fn (Diary $diary) => $diary->getKey(), $closed), 999999] as $id) {
            $response = $this->followingRedirects()->get("/diary/{$id}")->assertOk();

            $this->assertSame($login, $this->tags($response));
            $response->assertDontSee(' entry');
        }
    }

    public function test_the_tags_do_not_name_a_closed_entry_even_for_those_who_may_read_it(): void
    {
        $diary = $this->diary(Visibility::Members, 'Members entry');

        foreach ([$diary->member, Member::factory()->create()] as $reader) {
            $this->assertSame('Our town', $this->tags($this->actingAs($reader)->get("/diary/{$diary->getKey()}")->assertOk())['og:title']);
        }
    }

    public function test_the_tags_stop_naming_an_entry_once_the_site_serves_none_to_the_web(): void
    {
        $diary = $this->diary(Visibility::Open, 'Open entry');
        $reader = Member::factory()->create();
        $this->assertSame('Open entry', $this->tags($this->actingAs($reader)->get("/diary/{$diary->getKey()}"))['og:title']);

        $this->setSnsSetting(SnsSettingKey::DiaryAllowWebPublic, false);

        $this->assertSame('Our town', $this->tags($this->get("/diary/{$diary->getKey()}")->assertOk())['og:title']);
    }

    public function test_a_site_that_writes_its_own_tags_gets_only_those(): void
    {
        config(['openpne.security.operator_raw_html' => true]);
        $diary = $this->diary(Visibility::Open, 'Open entry');
        $this->setSnsSetting(SnsSettingKey::ModernHtmlHead, '<meta name="twitter:title" content="Written by the site">');

        $this->assertSame(['twitter:title' => 'Written by the site'], $this->tags($this->get("/diary/{$diary->getKey()}")));

        $this->setSnsSetting(SnsSettingKey::ModernHtmlHead, '<meta name="twitter:site" content="@ourtown">');

        $this->assertSame('Open entry', $this->tags($this->get("/diary/{$diary->getKey()}"))['og:title']);
    }

    private function diary(Visibility $visibility, string $title): Diary
    {
        return Diary::factory()->create(['title' => $title, 'visibility' => $visibility]);
    }

    /** @return array<string, string> the first tag of each name, as a reader takes them */
    private function tags(TestResponse $response): array
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8">'.$response->getContent());

        $tags = [];
        /** @var DOMElement $meta */
        foreach ($document->getElementsByTagName('meta') as $meta) {
            $name = $meta->getAttribute('property') ?: $meta->getAttribute('name');
            if (str_starts_with($name, 'og:') || str_starts_with($name, 'twitter:')) {
                $tags[$name] ??= $meta->getAttribute('content');
            }
        }

        return $tags;
    }
}
