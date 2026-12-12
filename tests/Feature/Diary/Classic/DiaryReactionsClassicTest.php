<?php

namespace Tests\Feature\Diary\Classic;

use App\Features\Reactions\ReactionResponse;
use App\Features\Reactions\ReactionVocabulary;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Member;
use App\Support\Visibility;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DiaryReactionsClassicTest extends TestCase
{
    use RefreshDatabase;

    private const HEART = "\u{2764}\u{FE0F}";

    public function test_the_entry_and_each_comment_carry_their_reactions_as_a_working_form(): void
    {
        $viewer = Member::factory()->create();
        $diary = Diary::factory()->create(['visibility' => Visibility::Members]);
        $reacted = DiaryComment::factory()->for($diary)->create(['number' => 1]);
        $bare = DiaryComment::factory()->for($diary)->create(['number' => 2]);
        $this->react($diary, $viewer, self::HEART);
        $this->react($diary, Member::factory()->create(), self::HEART);
        $this->react($diary, Member::factory()->create(), ReactionVocabulary::LIKE);
        $this->react($reacted, Member::factory()->create(), ReactionVocabulary::LIKE);

        $page = $this->page($viewer, $diary);

        $entry = $this->box($page, $diary);
        $this->assertSame(
            [[self::HEART, '2', 'true', "/diary/{$diary->getKey()}/reactions/delete"], [ReactionVocabulary::LIKE, '1', 'false', "/diary/{$diary->getKey()}/reactions"]],
            $this->chips($entry),
        );
        $this->assertSame("/diary/{$diary->getKey()}/reactions", $this->path($entry->getAttribute('data-reactions-list')));
        $this->assertSame([[ReactionVocabulary::LIKE, '1', 'false', "/diary/comment/{$reacted->getKey()}/reactions"]], $this->chips($this->box($page, $reacted)));
        // No chip yet, and still a way to add the first one.
        $this->assertSame([], $this->chips($this->box($page, $bare)));
        $summary = $this->box($page, $bare)->querySelector('details.reactionAdd summary');
        // An icon on screen, named for a screen reader and a pointer's tip.
        $this->assertSame(__('Add a reaction'), $summary->getAttribute('title'));
        $this->assertSame(__('Add a reaction'), trim($summary->textContent));
    }

    public function test_every_button_names_its_own_target_and_the_form_asks_for_the_page_back(): void
    {
        $viewer = Member::factory()->create();
        $diary = Diary::factory()->create(['visibility' => Visibility::Members]);
        $this->react($diary, $viewer, self::HEART);

        $box = $this->box($this->page($viewer, $diary), $diary);
        $form = $box->querySelector('form');

        $this->assertSame('page', $form->querySelector('input[name="respond"]')->getAttribute('value'));
        $this->assertNotNull($form->querySelector('input[name="_token"]'));
        $picker = [];
        foreach ($form->querySelectorAll('.reactionPicker button') as $button) {
            $picker[$button->getAttribute('value')] = [$button->getAttribute('aria-pressed'), $this->path($button->getAttribute('formaction'))];
        }
        $expected = [];
        foreach (ReactionVocabulary::all() as $emoji) {
            $expected[$emoji] = $emoji === self::HEART
                ? ['true', "/diary/{$diary->getKey()}/reactions/delete"]
                : ['false', "/diary/{$diary->getKey()}/reactions"];
        }
        $this->assertSame($expected, $picker);
        foreach ($form->querySelectorAll('button') as $button) {
            $this->assertSame('submit', $button->getAttribute('type'));
            $this->assertSame('emoji', $button->getAttribute('name'));
            $this->assertNotNull($button->getAttribute('formaction'));
        }
    }

    public function test_the_script_and_stylesheet_ship_once_with_the_box(): void
    {
        $viewer = Member::factory()->create();
        $diary = Diary::factory()->create(['visibility' => Visibility::Members]);
        DiaryComment::factory()->for($diary)->count(2)->create();

        $html = $this->actingAs($viewer)->get("/diary/{$diary->getKey()}")->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'js/classic-reactions.js'));
        $this->assertSame(1, substr_count($html, 'css/classic-reactions.css'));

        // The script reads its words from its own tag; without them a tip ends in a bare number.
        $script = HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('script[src*="js/classic-reactions.js"]');
        $this->assertSame(__('and :count more'), $script?->getAttribute('data-more-label'));
        $this->assertSame(__('Reactions'), $script->getAttribute('data-reactions-label'));
        $this->assertSame(__('Close'), $script->getAttribute('data-close-label'));
        $this->assertSame(__('AI'), $script->getAttribute('data-ai-label'));
        $this->assertStringEndsWith('/images/no_image.gif', (string) $script->getAttribute('data-no-image'));
        $this->assertStringEndsWith('/member/__member__', (string) $script->getAttribute('data-profile-url'));
    }

    public function test_a_guest_on_a_web_public_entry_is_shown_no_reactions(): void
    {
        $diary = Diary::factory()->create(['visibility' => Visibility::Open]);
        $this->react($diary, Member::factory()->create(), ReactionVocabulary::LIKE);

        $this->get("/diary/{$diary->getKey()}")
            ->assertOk()
            ->assertDontSee('class="like"', false)
            ->assertDontSee('classic-reactions', false);
    }

    private function react(Diary|DiaryComment $target, Member $member, string $emoji): void
    {
        DB::table('reactions')->insert([
            'reactable_type' => $target->getMorphClass(),
            'reactable_id' => $target->getKey(),
            'member_id' => $member->getKey(),
            'emoji' => $emoji,
            'created_at' => now(),
        ]);
    }

    private function page(Member $viewer, Diary $diary): HTMLDocument
    {
        $html = (string) $this->actingAs($viewer)->get("/diary/{$diary->getKey()}")->assertOk()->getContent();

        return HTMLDocument::createFromString($html, LIBXML_NOERROR);
    }

    private function box(HTMLDocument $page, Diary|DiaryComment $item): Element
    {
        $box = $page->getElementById(ReactionResponse::anchor($item));
        $this->assertNotNull($box, 'no reactions box for '.ReactionResponse::anchor($item));

        return $box;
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
