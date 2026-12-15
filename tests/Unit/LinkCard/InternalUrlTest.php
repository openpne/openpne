<?php

declare(strict_types=1);

namespace Tests\Unit\LinkCard;

use App\LinkCard\InternalCardTarget;
use App\LinkCard\InternalUrl;
use App\LinkCard\LinkUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Two answers, not one, and the tests are mostly about the gap between them: an address of this site
 * that resolves to nothing is still ours, and must never be handed to the fetcher.
 */
class InternalUrlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://sns.example.com']);
    }

    /**
     * @return list<array{string, InternalCardTarget, int}>
     */
    public static function canonicalRoutes(): array
    {
        return [
            'diary' => ['/diary/7', InternalCardTarget::Diary, 7],
            'topic' => ['/topics/7', InternalCardTarget::Topic, 7],
            'event' => ['/events/7', InternalCardTarget::Event, 7],
            'timeline post' => ['/timeline/7', InternalCardTarget::TimelinePost, 7],
            'group' => ['/groups/7', InternalCardTarget::Group, 7],
            'member' => ['/member/7', InternalCardTarget::Member, 7],
            'talk message' => ['/groups/3/talk?m=7', InternalCardTarget::TalkMessage, 7],
        ];
    }

    #[DataProvider('canonicalRoutes')]
    public function test_it_resolves_each_canonical_route(string $path, InternalCardTarget $expected, int $id): void
    {
        $link = $this->read('https://sns.example.com'.$path);

        $this->assertTrue($link->isSelfHosted);
        $this->assertSame($expected, $link->target);
        $this->assertSame($id, $link->recordId);
    }

    public function test_another_host_is_not_ours_however_it_is_spelled(): void
    {
        foreach (['https://example.com/diary/7', 'https://sns.example.com.evil.test/diary/7', 'https://evil.test/diary/7'] as $url) {
            $link = $this->read($url);

            $this->assertFalse($link->isSelfHosted, "{$url} was read as one of ours.");
            $this->assertNull($link->target);
        }
    }

    public function test_a_stored_percent_encoded_spelling_of_our_host_is_ours(): void
    {
        config(['app.url' => 'https://例.jp']);

        $link = InternalUrl::of('https://%e4%be%8b.jp/diary/7');

        $this->assertTrue($link->isSelfHosted);
        $this->assertSame(InternalCardTarget::Diary, $link->target);
        $this->assertSame(7, $link->recordId);
    }

    public function test_a_stored_spelling_ending_in_a_percent_encoded_full_stop_is_ours(): void
    {
        $link = InternalUrl::of('https://sns.example.com%e3%80%82/diary/7');

        $this->assertTrue($link->isSelfHosted);
        $this->assertSame(InternalCardTarget::Diary, $link->target);
    }

    /** @return array<string, array{string}> */
    public static function spellingsOfOneHost(): array
    {
        return [
            'raw' => ['https://例.jp'],
            'raw, ideographic full stop at the end' => ['https://例.jp。'],
            'raw, fullwidth full stop at the end' => ['https://例.jp．'],
            'percent-encoded' => ['https://%E4%BE%8B.jp'],
            'percent-encoded, lowercase, full stop at the end' => ['https://%e4%be%8b.jp%e3%80%82'],
            'punycode, uppercase, trailing dot' => ['https://XN--FSQ.JP.'],
            'default port' => ['https://xn--fsq.jp:443'],
        ];
    }

    #[DataProvider('spellingsOfOneHost')]
    public function test_every_spelling_of_our_host_reads_as_ours_against_every_other(string $configured): void
    {
        config(['app.url' => $configured]);

        foreach (self::spellingsOfOneHost() as [$spelling]) {
            $once = (string) LinkUrl::normalize($spelling.'/diary/7');

            foreach ([$spelling.'/diary/7', $once, (string) LinkUrl::normalize($once)] as $stored) {
                $link = InternalUrl::of($stored);

                $this->assertTrue($link->isSelfHosted, "{$stored} was not read as ours under {$configured}.");
                $this->assertSame(InternalCardTarget::Diary, $link->target);
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function nearSpellingsOfAnotherHost(): array
    {
        return [
            'percent-encoded name of another domain' => ['https://%E4%BE%8B.example/diary/7'],
            'our name as the prefix of a longer suffix' => ['https://例.jpn/diary/7'],
            'our host on another port' => ['https://例.jp:8443/diary/7'],
        ];
    }

    #[DataProvider('nearSpellingsOfAnotherHost')]
    public function test_a_near_spelling_of_another_authority_is_not_ours(string $url): void
    {
        config(['app.url' => 'https://例.jp。']);

        $this->assertFalse(InternalUrl::of($url)->isSelfHosted);
    }

    public function test_the_scheme_does_not_decide_whose_host_it_is(): void
    {
        // http and https of this site are the same server, and requesting one because the other is
        // configured is exactly the self-fetch this exists to stop.
        $link = $this->read('http://sns.example.com/diary/7');

        $this->assertTrue($link->isSelfHosted);
        $this->assertSame(InternalCardTarget::Diary, $link->target);
    }

    public function test_a_port_this_app_would_never_fetch_never_reaches_the_question(): void
    {
        // normalize() refuses it, so the body's next URL takes its place and nothing is ever stored
        // under this address — internal or otherwise.
        $this->assertNull(LinkUrl::normalize('https://sns.example.com:8080/diary/7'));
    }

    public function test_a_site_served_on_such_a_port_has_no_internal_links_at_all(): void
    {
        // The other side of the same rule: the configured URL is refused too, so nothing matches it.
        config(['app.url' => 'http://localhost:8080']);

        $this->assertFalse($this->read('http://localhost/diary/7')->isSelfHosted);
    }

    public function test_our_host_is_ours_even_where_no_card_can_be_built(): void
    {
        // The OpenPNE 3 spellings, the list pages, and the sibling routes whose segment is a word.
        foreach (['/diary', '/diary/edit/7', '/timeline/new', '/groups/mine', '/member/search', '/', '/groups/3/talk'] as $path) {
            $link = $this->read('https://sns.example.com'.$path);

            $this->assertTrue($link->isSelfHosted, "{$path} was read as somewhere else.");
            $this->assertNull($link->target, "{$path} resolved to a card.");
            $this->assertNull($link->recordId);
        }
    }

    public function test_a_segment_that_is_not_a_positive_number_names_no_record(): void
    {
        foreach (['/diary/abc', '/diary/7a', '/diary/0', '/diary/-1', '/diary/7.5', '/diary/9999999999999999999999'] as $path) {
            $link = $this->read('https://sns.example.com'.$path);

            $this->assertTrue($link->isSelfHosted);
            $this->assertNull($link->target, "{$path} resolved to a card.");
        }
    }

    public function test_a_trailing_slash_names_the_same_page(): void
    {
        $link = $this->read('https://sns.example.com/diary/7/');

        $this->assertSame(InternalCardTarget::Diary, $link->target);
        $this->assertSame(7, $link->recordId);
    }

    public function test_a_deeper_path_under_a_known_prefix_resolves_to_nothing(): void
    {
        foreach (['/diary/7/comments', '/groups/3/topics', '/member/7/timeline'] as $path) {
            $this->assertNull($this->read('https://sns.example.com'.$path)->target, "{$path} resolved to a card.");
        }
    }

    public function test_a_conversation_needs_the_message_in_its_query(): void
    {
        // The page is the record's address, so what identifies the message is the deep link's `m`.
        $this->assertNull($this->read('https://sns.example.com/groups/3/talk')->target);
        $this->assertNull($this->read('https://sns.example.com/groups/3/talk?m=abc')->target);
        $this->assertSame(7, $this->read('https://sns.example.com/groups/3/talk?m=7&x=1')->recordId);
        // The path's own group rides along for talk, and only for talk — the render refuses a
        // message reached through another room's path.
        $this->assertSame(3, $this->read('https://sns.example.com/groups/3/talk?m=7')->groupId);
        $this->assertNull($this->read('https://sns.example.com/diary/7')->groupId);
    }

    public function test_a_query_past_max_input_vars_still_resolves(): void
    {
        // Not through read(): under a higher limit the URL outgrows what a body can store.
        $fields = implode('&', array_fill(0, (int) ini_get('max_input_vars') + 1, 'a'));

        $this->assertSame(InternalCardTarget::Diary, InternalUrl::of("https://sns.example.com/diary/7?{$fields}")->target);
        $this->assertSame(7, InternalUrl::of("https://sns.example.com/groups/3/talk?m=7&{$fields}")->recordId);
        // The page never sees an `m` past the limit, so it opens on the room's latest messages.
        $this->assertNull(InternalUrl::of("https://sns.example.com/groups/3/talk?{$fields}&m=7")->target);
    }

    public function test_the_message_is_read_as_the_page_reads_its_query(): void
    {
        $this->assertNull($this->read('https://sns.example.com/groups/3/talk?m=7&m[]=8')->target);
        $this->assertSame(8, $this->read('https://sns.example.com/groups/3/talk?m[]=7&m=8')->recordId);
        $this->assertSame(7, $this->read('https://sns.example.com/groups/3/talk?+m=7')->recordId);
    }

    public function test_a_query_on_another_kind_does_not_stop_it_resolving(): void
    {
        // normalize() keeps the query in full, so a link copied with tracking parameters is a
        // different row from the bare one — and both name the same page.
        $link = $this->read('https://sns.example.com/diary/7?utm_source=x');

        $this->assertSame(InternalCardTarget::Diary, $link->target);
        $this->assertSame(7, $link->recordId);
    }

    public function test_an_app_served_from_a_sub_directory_carries_its_prefix(): void
    {
        config(['app.url' => 'https://example.com/sns']);

        $this->assertSame(InternalCardTarget::Diary, $this->read('https://example.com/sns/diary/7')->target);
        // Same host, but not one of this app's pages.
        $this->assertNull($this->read('https://example.com/diary/7')->target);
        $this->assertTrue($this->read('https://example.com/diary/7')->isSelfHosted);
    }

    /** As the app sees a URL: normalised first, exactly as a body's is before it is stored. */
    private function read(string $url): InternalUrl
    {
        $normalized = LinkUrl::normalize($url);

        $this->assertNotNull($normalized, "{$url} is not a URL this app would store at all.");

        return InternalUrl::of($normalized);
    }
}
