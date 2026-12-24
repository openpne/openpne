<?php

declare(strict_types=1);

namespace Tests\Feature\Reactions;

use App\Features\Reactions\Queries\ReactionAggregates;
use App\Features\Reactions\ReactionVocabulary;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Member;
use App\Support\Feature;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Every fixture holds a reaction row, so a surface that skipped the gate would still show one. */
class ReactionsFeatureToggleTest extends TestCase
{
    use RefreshDatabase;

    public function test_switched_off_the_aggregates_are_empty_and_back_on_they_return(): void
    {
        $viewer = Member::factory()->create();
        $diary = Diary::factory()->create(['visibility' => Visibility::Members]);
        $this->react($diary, $viewer);

        $this->switchReactions(false);
        $this->assertSame([], app(ReactionAggregates::class)($viewer, Diary::class, [(int) $diary->getKey()]));
        $this->assertSame([], ReactionVocabulary::offered());

        $this->switchReactions(true);
        $this->assertSame(
            [(int) $diary->getKey() => [['emoji' => ReactionVocabulary::LIKE, 'count' => 1, 'mine' => true]]],
            app(ReactionAggregates::class)($viewer, Diary::class, [(int) $diary->getKey()]),
        );
        $this->assertSame(ReactionVocabulary::all(), array_column(ReactionVocabulary::offered(), 'emoji'));
    }

    public function test_switched_off_the_routes_answer_404_and_write_nothing(): void
    {
        $viewer = Member::factory()->create();
        $diary = Diary::factory()->create(['visibility' => Visibility::Members]);
        $comment = DiaryComment::factory()->for($diary)->create(['number' => 1]);
        $this->react($diary, $viewer);
        $this->switchReactions(false);

        $this->actingAs($viewer);
        $this->postJson("/diary/{$diary->getKey()}/reactions", ['emoji' => "\u{2705}"])->assertNotFound();
        $this->postJson("/diary/{$diary->getKey()}/reactions/delete", ['emoji' => ReactionVocabulary::LIKE])->assertNotFound();
        $this->getJson("/diary/{$diary->getKey()}/reactions")->assertNotFound();
        $this->postJson("/diary/comment/{$comment->getKey()}/reactions", ['emoji' => "\u{2705}"])->assertNotFound();
        // The Classic form's request, too.
        $this->post("/diary/{$diary->getKey()}/reactions", ['emoji' => "\u{2705}", 'respond' => 'page'])->assertNotFound();

        $this->assertDatabaseCount('reactions', 1);
    }

    public function test_switched_off_the_modern_diary_carries_no_chips_and_offers_nothing(): void
    {
        config(['openpne.surface_mode' => 'modern_default']);
        $viewer = Member::factory()->create();
        $diary = Diary::factory()->create(['visibility' => Visibility::Members]);
        $comment = DiaryComment::factory()->for($diary)->create(['number' => 1]);
        $this->react($diary, $viewer);
        $this->react($comment, $viewer);
        $this->switchReactions(false);

        $this->actingAs($viewer)->get("/diary/{$diary->getKey()}")->assertInertia(fn ($page) => $page
            ->where('diary.reactions', [])
            ->where('thread.comments.0.reactions', [])
            ->where('reactionVocabulary', [])
            ->where('enabledFeatures.reactions', false)
            ->etc());
    }

    public function test_switched_off_the_classic_diary_draws_no_reactions_and_loads_no_script(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $viewer = Member::factory()->create();
        $diary = Diary::factory()->create(['visibility' => Visibility::Members]);
        $comment = DiaryComment::factory()->for($diary)->create(['number' => 1]);
        $this->react($diary, $viewer);
        $this->react($comment, $viewer);

        $this->actingAs($viewer)->get("/diary/{$diary->getKey()}")
            ->assertSee('class="like"', false)
            ->assertSee('classic-reactions.js', false);

        $this->switchReactions(false);

        $this->actingAs($viewer)->get("/diary/{$diary->getKey()}")
            ->assertOk()
            ->assertDontSee('class="like"', false)
            ->assertDontSee('data-reactions', false)
            ->assertDontSee('classic-reactions.js', false);
    }

    private function switchReactions(bool $on): void
    {
        $this->setSnsSetting(Feature::Reactions->settingKey(), $on);
    }

    private function react(Diary|DiaryComment $target, Member $member): void
    {
        DB::table('reactions')->insert([
            'reactable_type' => $target->getMorphClass(),
            'reactable_id' => $target->getKey(),
            'member_id' => $member->getKey(),
            'emoji' => ReactionVocabulary::LIKE,
            'created_at' => now(),
        ]);
    }
}
