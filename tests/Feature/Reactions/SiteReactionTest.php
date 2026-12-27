<?php

declare(strict_types=1);

namespace Tests\Feature\Reactions;

use App\Features\Reactions\Actions\AddReaction;
use App\Features\Reactions\Actions\DeleteSiteReaction;
use App\Features\Reactions\Exceptions\ReactionRefused;
use App\Features\Reactions\ReactionEffect;
use App\Features\Reactions\ReactionKind;
use App\Features\Reactions\ReactionVocabulary;
use App\Features\Timeline\TimelineReactionSurface;
use App\Models\File;
use App\Models\Member;
use App\Models\Reaction;
use App\Models\SiteReaction;
use App\Models\TimelinePost;
use App\Policies\FilePolicy;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SiteReactionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_site_has_confetti_on_one_emoji(): void
    {
        $this->assertSame(["\u{1F389}"], SiteReaction::query()->where('effect', ReactionEffect::Confetti)->pluck('name')->all());
        $this->assertContains(['emoji' => ReactionVocabulary::LIKE, 'effect' => 'none'], ReactionVocabulary::offered());
    }

    public function test_a_word_is_offered_given_and_read_with_its_face(): void
    {
        $member = Member::factory()->create();
        $post = TimelinePost::factory()->create();
        $word = SiteReaction::factory()->create(['name' => 'わかる', 'color' => 'red', 'effect' => 'rise']);
        $face = ['name' => 'わかる', 'color' => '#c62828', 'textColor' => '#ffffff', 'imageUrl' => null];

        $this->assertSame(['emoji' => $word->token(), 'effect' => 'rise', 'face' => $face], last(ReactionVocabulary::offered()));

        $this->actingAs($member)->postJson(route('timeline.reactions.store', $post), ['emoji' => $word->token()])
            ->assertOk()
            ->assertExactJson(['reactions' => [['emoji' => $word->token(), 'count' => 1, 'mine' => true, 'face' => $face]]]);
        $this->getJson(route('timeline.reactions.index', $post))->assertOk()->assertJsonPath('groups.0.face', $face);
    }

    public function test_a_rename_changes_what_was_already_given(): void
    {
        [$member, $post, $word] = $this->givenWord();
        $word->update(['name' => 'なるほど']);

        $this->actingAs($member)->getJson(route('timeline.reactions.index', $post))->assertJsonPath('groups.0.face.name', 'なるほど');
    }

    public function test_one_switched_off_stays_where_it_was_given_and_can_be_taken_back_but_not_added(): void
    {
        [$member, $post, $word] = $this->givenWord();
        $word->update(['is_enabled' => false]);

        $this->assertNotContains($word->token(), ReactionVocabulary::all());
        $this->actingAs(Member::factory()->create())->postJson(route('timeline.reactions.store', $post), ['emoji' => $word->token()])->assertUnprocessable();
        $this->getJson(route('timeline.reactions.index', $post))->assertJsonPath('groups.0.count', 1);

        $this->actingAs($member)->postJson(route('timeline.reactions.delete', $post), ['emoji' => $word->token()])->assertOk()->assertExactJson(['reactions' => []]);
    }

    public function test_deleting_takes_away_what_was_given_and_the_file(): void
    {
        $picture = SiteReaction::factory()->picture()->create();
        $post = TimelinePost::factory()->create();
        $keep = $this->give(Member::factory()->create(), $post, ReactionVocabulary::LIKE);
        $gone = $this->give(Member::factory()->create(), $post, $picture->token());
        $file = $picture->file_id;

        app(DeleteSiteReaction::class)($picture);

        $this->assertModelMissing($picture);
        $this->assertModelMissing($gone);
        $this->assertModelExists($keep);
        $this->assertNull(File::query()->find($file));
    }

    public function test_a_picture_replaced_during_the_deletion_leaves_no_file(): void
    {
        $picture = SiteReaction::factory()->picture()->create();
        $this->give(Member::factory()->create(), TimelinePost::factory()->create(), $picture->token());
        $replacement = null;

        DB::listen(function (QueryExecuted $query) use (&$replacement, $picture): void {
            if ($replacement === null && str_starts_with($query->sql, 'delete from') && str_contains($query->sql, 'reactions')) {
                $replacement = File::factory()->create(['related_entity_type' => 'siteReaction', 'related_entity_id' => $picture->getKey()]);
                $old = $picture->file_id;
                SiteReaction::query()->whereKey($picture->getKey())->update(['file_id' => $replacement->getKey()]);
                File::query()->findOrFail($old)->delete();
            }
        });

        app(DeleteSiteReaction::class)($picture);

        $this->assertNotNull($replacement);
        $this->assertModelMissing($picture);
        $this->assertModelMissing($replacement);
    }

    public function test_an_emoji_cannot_be_deleted(): void
    {
        $like = SiteReaction::query()->where('name', ReactionVocabulary::LIKE)->sole();
        $given = $this->give(Member::factory()->create(), TimelinePost::factory()->create(), ReactionVocabulary::LIKE);

        app(DeleteSiteReaction::class)($like);

        $this->assertModelExists($like);
        $this->assertModelExists($given);
        $this->assertSame(ReactionKind::Emoji, $like->kind);
    }

    public function test_a_press_that_passed_the_rule_before_the_deletion_is_refused_after_it(): void
    {
        $member = Member::factory()->create();
        $post = TimelinePost::factory()->create();
        $word = SiteReaction::factory()->create();
        app(DeleteSiteReaction::class)($word);

        try {
            app(AddReaction::class)($member, $post, $word->token(), new TimelineReactionSurface);
            $this->fail('A reaction that is gone was given.');
        } catch (ReactionRefused) {
            $this->assertDatabaseCount('reactions', 0);
        }
    }

    /** As a restore of one table, or a row deleted by hand, would leave it. */
    public function test_a_reaction_whose_word_is_gone_is_drawn_nowhere(): void
    {
        [$member, $post, $word] = $this->givenWord();
        DB::table('site_reactions')->where('id', $word->id)->delete();

        $this->actingAs($member)->getJson(route('timeline.reactions.index', $post))->assertExactJson(['groups' => []]);
        $this->postJson(route('timeline.reactions.store', $post), ['emoji' => ReactionVocabulary::LIKE])
            ->assertExactJson(['reactions' => [['emoji' => ReactionVocabulary::LIKE, 'count' => 1, 'mine' => true]]]);
    }

    public function test_a_guest_may_fetch_a_reactions_picture(): void
    {
        $picture = SiteReaction::factory()->picture()->create();

        $this->assertTrue(app(FilePolicy::class)->view(null, $picture->file));
    }

    /** @return array{Member, TimelinePost, SiteReaction} */
    private function givenWord(): array
    {
        $member = Member::factory()->create();
        $post = TimelinePost::factory()->create();
        $word = SiteReaction::factory()->create();
        $this->give($member, $post, $word->token());

        return [$member, $post, $word];
    }

    private function give(Member $member, TimelinePost $post, string $emoji): Reaction
    {
        return Reaction::query()->forceCreate(['reactable_type' => $post->getMorphClass(), 'reactable_id' => $post->getKey(), 'member_id' => $member->getKey(), 'emoji' => $emoji]);
    }
}
