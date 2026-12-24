<?php

namespace Tests\Feature\Timeline\Classic;

use App\Features\Reactions\ReactionResponse;
use App\Features\Reactions\ReactionVocabulary;
use App\Models\Gadget;
use App\Models\Member;
use App\Models\SiteReaction;
use App\Models\TimelinePost;
use App\Services\GadgetService;
use App\Support\SnsSettingKey;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TimelineReactionsClassicTest extends TestCase
{
    use RefreshDatabase;

    private const HEART = "\u{2764}\u{FE0F}";

    private const FETCH = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'text/html'];

    /** @return iterable<string, array{string}> */
    public static function screens(): iterable
    {
        yield 'all' => ['index'];
        yield 'member' => ['member'];
        yield 'tag' => ['tag'];
        yield 'thread' => ['show'];
    }

    #[DataProvider('screens')]
    public function test_every_screen_gives_the_post_and_its_replies_a_working_box(string $screen): void
    {
        $viewer = Member::factory()->create();
        [$post, $reacted, $bare] = $this->thread($viewer);
        $this->react($post, $viewer, self::HEART);
        $this->react($post, Member::factory()->create(), ReactionVocabulary::LIKE);
        $this->react($reacted, Member::factory()->create(), ReactionVocabulary::LIKE);

        $page = $this->html($viewer, $this->url($screen, $post));

        $box = $this->box($page, $post);
        $this->assertSame([
            [self::HEART, '1', 'true', "/timeline/{$post->getKey()}/reactions/delete"],
            [ReactionVocabulary::LIKE, '1', 'false', "/timeline/{$post->getKey()}/reactions"],
        ], $this->chips($box));
        $this->assertSame("/timeline/{$post->getKey()}/reactions", $this->path($box->getAttribute('data-reactions-list')));
        $this->assertSame('page', $box->querySelector('input[name="respond"]')?->getAttribute('value'));
        $this->assertSame([[ReactionVocabulary::LIKE, '1', 'false', "/timeline/{$reacted->getKey()}/reactions"]], $this->chips($this->box($page, $reacted)));
        $this->assertSame("/timeline/{$reacted->getKey()}/reactions", $this->path($this->box($page, $reacted)->getAttribute('data-reactions-list')));
        // No chip yet, and still a way to add the first one.
        $this->assertSame([], $this->chips($this->box($page, $bare)));
        $this->assertNotNull($this->box($page, $bare)->querySelector('details.reactionAdd summary'));
        $this->assertScriptsOnce($page->saveHtml());
    }

    public function test_a_word_is_drawn_by_its_face_and_is_no_button_to_others_once_switched_off(): void
    {
        [$viewer, $holder] = Member::factory()->count(2)->create();
        $post = $this->thread($viewer)[0];
        $word = SiteReaction::factory()->create(['name' => '<b>わかる', 'color' => 'orange', 'effect' => 'rise']);
        $this->react($post, $holder, $word->token());

        $box = $this->box($this->html($viewer, route('timeline.show', $post)), $post);
        $this->assertSame([[$word->token(), '1', 'false', "/timeline/{$post->getKey()}/reactions"]], $this->chips($box));
        $face = $box->querySelector('.reactionChips .reactionWord');
        $this->assertSame(['<b>わかる', 'background-color: #f97316; color: #000000'], [$face?->textContent, $face?->getAttribute('style')]);
        $option = $box->querySelector('.reactionPickerOwn button');
        $this->assertSame([$word->token(), 'rise'], [$option?->getAttribute('value'), $option?->getAttribute('data-reaction-effect')]);
        $this->assertCount(8, $box->querySelectorAll('.reactionPickerEmoji button'));

        $word->update(['is_enabled' => false]);

        $box = $this->box($this->html($viewer, route('timeline.show', $post)), $post);
        $this->assertSame([], $this->chips($box));
        $this->assertSame($word->token(), $box->querySelector('span.reactionChip')?->getAttribute('data-emoji'));
        $this->assertNull($box->querySelector('.reactionPickerOwn'));

        SiteReaction::query()->update(['is_enabled' => false]);
        $page = $this->html($holder, route('timeline.show', $post));
        $this->assertScriptsOnce($page->saveHtml());
        $this->assertNull($this->box($page, $post)->querySelector('.reactionAdd'));
        $this->assertSame("/timeline/{$post->getKey()}/reactions/delete", $this->chips($this->box($this->html($holder, route('timeline.show', $post)), $post))[0][3]);
    }

    public function test_the_fragments_carry_the_boxes_and_never_the_script(): void
    {
        $viewer = Member::factory()->create();
        [$post, $reacted] = $this->thread($viewer);
        $this->react($reacted, $viewer, ReactionVocabulary::LIKE);

        $fragments = [];
        foreach ([route('timeline.index.rows'), route('timeline.member.rows', $viewer), route('timeline.tag.rows', 'op4')] as $url) {
            $rows = $fragments[] = $this->fragment($viewer, $url);
            $this->assertNotNull($this->box($rows, $post)->querySelector('details.reactionAdd'), $url);
            $this->assertSame([[ReactionVocabulary::LIKE, '1', 'true', "/timeline/{$reacted->getKey()}/reactions/delete"]], $this->chips($this->box($rows, $reacted)), $url);
        }

        $replies = $this->fragment($viewer, route('timeline.replies', ['timelinePost' => $post, 'replies' => 'after-0']));
        $this->assertSame([[ReactionVocabulary::LIKE, '1', 'true', "/timeline/{$reacted->getKey()}/reactions/delete"]], $this->chips($this->box($replies, $reacted)));

        $html = (string) $this->actingAs($viewer)->postJson(route('timeline.reply.store', $post), ['body' => 'Answered'])->assertCreated()->json('html');
        $answered = TimelinePost::query()->where('body', 'Answered')->sole();
        $box = $this->box(HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR), $answered);
        $this->assertNotNull($box->querySelector('details.reactionAdd'));

        foreach ([...array_map(fn (HTMLDocument $rows): string => $rows->saveHtml(), $fragments), $replies->saveHtml(), $html] as $fragment) {
            $this->assertStringNotContainsString('classic-reactions.js', $fragment);
        }
    }

    public function test_the_home_gadgets_draw_the_same_post_twice_with_one_script(): void
    {
        foreach (['timelineAll', 'timelineFriend'] as $order => $name) {
            Gadget::create(['context' => 'home', 'zone' => 'contents', 'name' => $name, 'sort_order' => $order]);
        }
        app(GadgetService::class)->clearCache();
        $viewer = Member::factory()->create();
        [$post, $reacted] = $this->thread($viewer);
        $this->react($post, $viewer, ReactionVocabulary::LIKE);
        $this->react($reacted, $viewer, self::HEART);

        $html = (string) $this->actingAs($viewer)->get('/')->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'id="'.ReactionResponse::anchor($post).'"'));
        $this->assertSame(2, substr_count($html, 'id="'.ReactionResponse::anchor($reacted).'"'));
        $pressed = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelectorAll('.like .reactionChips [aria-pressed="true"]');
        $this->assertCount(4, $pressed);
        $this->assertScriptsOnce($html);
    }

    public function test_the_profile_gadget_draws_the_box(): void
    {
        Gadget::create(['context' => 'profile', 'zone' => 'contents', 'name' => 'timelineProfile', 'sort_order' => 0]);
        app(GadgetService::class)->clearCache();
        $owner = Member::factory()->create();
        $post = TimelinePost::factory()->create(['member_id' => $owner->getKey()]);
        $viewer = Member::factory()->create();

        $page = $this->html($viewer, route('member.profile.show', $owner));

        $this->assertNotNull($this->box($page, $post)->querySelector('details.reactionAdd'));
        $this->assertScriptsOnce($page->saveHtml());
    }

    public function test_the_page_reads_its_reactions_in_one_query(): void
    {
        $viewer = Member::factory()->create();
        foreach (range(1, 5) as $i) {
            $this->thread($viewer);
        }

        $counts = $this->actingAs($viewer)->applicationQueryCounts(fn () => $this->get(route('timeline.index'))->assertOk());

        $reads = array_filter($counts, fn (string $sql): bool => str_contains($sql, '"reactions"') || str_contains($sql, '`reactions`'), ARRAY_FILTER_USE_KEY);
        // The chips and the friends' names, each read once for the whole page.
        $this->assertSame([1, 1], array_values($reads));
    }

    #[DataProvider('screens')]
    public function test_switched_off_no_screen_draws_a_box_or_loads_the_script(string $screen): void
    {
        $viewer = Member::factory()->create();
        [$post, $reacted] = $this->thread($viewer);
        $this->react($reacted, $viewer, ReactionVocabulary::LIKE);
        $this->setSnsSetting(SnsSettingKey::FeatureReactionsEnabled, false);

        $html = $this->html($viewer, $this->url($screen, $post))->saveHtml();

        $this->assertStringNotContainsString('class="like"', $html);
        $this->assertStringNotContainsString('classic-reactions', $html);
    }

    /** @return array{TimelinePost, TimelinePost, TimelinePost} the post, a reply, and a later reply */
    private function thread(Member $author): array
    {
        $post = TimelinePost::factory()->create(['member_id' => $author->getKey(), 'body' => 'Rooted #op4', 'created_at' => now()->subMinutes(3)]);
        $post->tags()->create(['tag' => 'op4', 'offset' => 7, 'length' => 4]);
        $reacted = TimelinePost::factory()->replyTo($post)->create(['created_at' => now()->subMinutes(2)]);
        $bare = TimelinePost::factory()->replyTo($post)->create(['created_at' => now()->subMinute()]);

        return [$post, $reacted, $bare];
    }

    private function url(string $screen, TimelinePost $post): string
    {
        return match ($screen) {
            'index' => route('timeline.index'),
            'member' => route('timeline.member', $post->member),
            'tag' => route('timeline.tag', 'op4'),
            'show' => route('timeline.show', $post),
        };
    }

    private function react(TimelinePost $post, Member $member, string $emoji): void
    {
        DB::table('reactions')->insert([
            'reactable_type' => $post->getMorphClass(),
            'reactable_id' => $post->getKey(),
            'member_id' => $member->getKey(),
            'emoji' => $emoji,
            'created_at' => now(),
        ]);
    }

    private function html(Member $viewer, string $url): HTMLDocument
    {
        return HTMLDocument::createFromString((string) $this->actingAs($viewer)->get($url)->assertOk()->getContent(), LIBXML_NOERROR);
    }

    private function fragment(Member $viewer, string $url): HTMLDocument
    {
        $html = (string) $this->actingAs($viewer)->withHeaders(self::FETCH)->get($url)->assertOk()->getContent();

        return HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR);
    }

    private function box(HTMLDocument $page, TimelinePost $item): Element
    {
        $box = $page->getElementById(ReactionResponse::anchor($item));
        $this->assertNotNull($box, 'no reactions box for '.ReactionResponse::anchor($item));

        return $box;
    }

    private function assertScriptsOnce(string $html): void
    {
        $this->assertSame(1, substr_count($html, 'js/classic-reactions.js'));
        $this->assertSame(1, substr_count($html, 'css/classic-reactions.css'));
    }

    /** @return list<array{string, string, string, string}> emoji, count, pressed, target */
    private function chips(Element $box): array
    {
        $chips = [];
        foreach ($box->querySelectorAll('.reactionChips button') as $button) {
            $chips[] = [
                $button->getAttribute('value'),
                $button->querySelector('.reactionCount')->textContent,
                $button->getAttribute('aria-pressed'),
                $this->path($button->getAttribute('formaction')),
            ];
        }

        return $chips;
    }

    private function path(?string $url): string
    {
        return (string) parse_url((string) $url, PHP_URL_PATH);
    }
}
