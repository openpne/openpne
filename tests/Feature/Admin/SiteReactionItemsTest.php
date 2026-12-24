<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Features\Reactions\ReactionColor;
use App\Features\Reactions\ReactionEffect;
use App\Features\Reactions\ReactionKind;
use App\Models\Member;
use App\Models\SiteReaction;
use App\Models\TimelinePost;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Support\ImageBytes;
use Tests\TestCase;

class SiteReactionItemsTest extends TestCase
{
    use RefreshDatabase;

    private const WORD = ['kind' => 'word', 'name' => 'わかる', 'color' => 'green', 'image' => null, 'effect' => 'rise', 'is_enabled' => true];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->actingAsAdmin();
    }

    public function test_adds_a_word_after_the_others(): void
    {
        $this->post('/admin/site-reactions', [...self::WORD, 'name' => ' わかる '])->assertSessionHasNoErrors();

        $word = SiteReaction::query()->orderByDesc('sort_order')->first();
        $this->assertSame(['わかる', ReactionKind::Word, ReactionColor::Green, ReactionEffect::Rise, true], [$word->name, $word->kind, $word->color, $word->effect, $word->is_enabled]);
        $this->assertSame(1, DB::table('admin_operations')->where('subject', 'site_reaction')->count());
    }

    public function test_refuses_a_word_too_long_or_already_there(): void
    {
        $word = SiteReaction::factory()->create(['name' => 'わかる']);

        foreach (['わかる', 'わかる　', str_repeat('あ', 13), '  ', '　', "\u{200B}"] as $name) {
            $this->post('/admin/site-reactions', [...self::WORD, 'name' => $name])->assertSessionHasErrors('name');
        }
        $this->post("/admin/site-reactions/{$word->id}", ['name' => 'わかる', 'color' => 'red'])->assertSessionHasNoErrors();
        $this->assertSame(ReactionColor::Red, $word->refresh()->color);
    }

    public function test_adds_a_picture_and_replaces_its_file(): void
    {
        $this->post('/admin/site-reactions', [...self::WORD, 'kind' => 'picture', 'name' => 'おにぎり'])->assertSessionHasErrors('image');
        $this->post('/admin/site-reactions', [...self::WORD, 'kind' => 'picture', 'name' => 'おにぎり', 'image' => $this->png()])->assertSessionHasNoErrors();

        $picture = SiteReaction::query()->where('kind', ReactionKind::Picture)->sole();
        $first = $picture->file;
        $this->assertSame('siteReaction', $first->related_entity_type);
        $this->assertNull($picture->color);

        $this->post("/admin/site-reactions/{$picture->id}", ['name' => 'おむすび'])->assertSessionHasNoErrors();
        $this->assertSame([$first->id, 'おむすび'], [$picture->refresh()->file_id, $picture->name]);

        $this->post("/admin/site-reactions/{$picture->id}", ['image' => $this->png()])->assertSessionHasNoErrors();
        $this->assertNotSame($first->id, $picture->refresh()->file_id);
        $this->assertModelMissing($first);
    }

    public function test_a_picture_may_weigh_what_the_site_takes(): void
    {
        // What the browser makes of a detailed photo weighs up to the site's limit, not less.
        $heavy = UploadedFile::fake()->createWithContent('a.png', ImageBytes::png(32, 32).str_repeat("\0", 1500 * 1024));

        $this->post('/admin/site-reactions', [...self::WORD, 'kind' => 'picture', 'name' => 'おにぎり', 'image' => $heavy])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('site_reactions', ['name' => 'おにぎり']);
    }

    public function test_an_emoji_offers_its_effect_and_switch_only(): void
    {
        $emoji = SiteReaction::query()->where('kind', ReactionKind::Emoji)->firstOrFail();

        $this->get("/admin/site-reactions/{$emoji->id}/edit")->assertInertia(fn (AssertableInertia $page) => $page
            ->where('kind', 'emoji')
            ->where('deletable', false)
            ->where('values', ['effect' => $emoji->effect->value, 'is_enabled' => true]));
        $this->post("/admin/site-reactions/{$emoji->id}", ['effect' => 'bounce', 'name' => 'x', 'kind' => 'word', 'color' => 'red', 'image' => $this->png()])->assertSessionHasNoErrors();
        $this->delete("/admin/site-reactions/{$emoji->id}")->assertForbidden();

        $kept = $emoji->fresh();
        $this->assertSame([$emoji->name, ReactionKind::Emoji, null, null, ReactionEffect::Bounce], [$kept->name, $kept->kind, $kept->color, $kept->file_id, $kept->effect]);
    }

    public function test_the_kind_of_one_that_is_there_does_not_change(): void
    {
        $word = SiteReaction::factory()->create();

        $this->post("/admin/site-reactions/{$word->id}", ['kind' => 'picture', 'image' => $this->png()])->assertSessionHasNoErrors();

        $this->assertSame([ReactionKind::Word, null], [$word->refresh()->kind, $word->file_id]);
        $this->post('/admin/site-reactions', [...self::WORD, 'kind' => 'emoji', 'name' => '👻'])->assertSessionHasErrors('kind');
    }

    public function test_the_switch_and_the_order_in_the_list_are_recorded(): void
    {
        $emoji = SiteReaction::query()->firstOrFail();
        $count = fn (): int => DB::table('admin_operations')->where('subject', 'site_reaction')->count();

        $this->put("/admin/site-reactions/{$emoji->id}/enabled", ['enabled' => false])->assertRedirect();
        $this->assertFalse($emoji->refresh()->is_enabled);
        $this->assertSame(1, $count());

        $this->put('/admin/site-reactions/order', ['ids' => SiteReaction::query()->orderByDesc('sort_order')->pluck('id')->all()])->assertRedirect();
        $this->assertSame($emoji->id, SiteReaction::query()->orderByDesc('sort_order')->value('id'));
        $this->assertSame(2, $count());
    }

    public function test_deleting_the_picture_on_the_files_page_takes_away_what_was_given(): void
    {
        $picture = SiteReaction::factory()->picture()->create();
        $file = $picture->file;
        $post = TimelinePost::factory()->create();
        DB::table('reactions')->insert(['reactable_type' => $post->getMorphClass(), 'reactable_id' => $post->id, 'member_id' => Member::factory()->create()->id, 'emoji' => $picture->token()]);

        $this->post('/admin/files/delete', ['ids' => [$file->id]])->assertSessionHas('status');

        $this->assertModelMissing($picture);
        $this->assertModelMissing($file);
        $this->assertDatabaseCount('reactions', 0);
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('a.png', ImageBytes::png(32, 32));
    }
}
