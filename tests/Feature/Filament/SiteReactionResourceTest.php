<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Features\Reactions\ReactionColor;
use App\Features\Reactions\ReactionEffect;
use App\Features\Reactions\ReactionKind;
use App\Filament\Resources\Files\Pages\ListFiles;
use App\Filament\Resources\SiteReactions\Pages\CreateSiteReaction;
use App\Filament\Resources\SiteReactions\Pages\EditSiteReaction;
use App\Filament\Resources\SiteReactions\Pages\ListSiteReactions;
use App\Models\Member;
use App\Models\SiteReaction;
use App\Models\TimelinePost;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Support\ImageBytes;
use Tests\TestCase;

class SiteReactionResourceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();
    }

    public function test_creates_a_word_after_the_others(): void
    {
        Livewire::test(CreateSiteReaction::class)
            ->fillForm(['name' => ' わかる ', 'color' => 'green', 'effect' => 'rise'])
            ->call('create')
            ->assertHasNoFormErrors();

        $word = SiteReaction::query()->orderByDesc('sort_order')->first();
        $this->assertSame(['わかる', ReactionKind::Word, ReactionColor::Green, ReactionEffect::Rise, true], [$word->name, $word->kind, $word->color, $word->effect, $word->is_enabled]);
        $this->assertSame(1, DB::table('admin_operations')->where('subject', 'site_reaction')->count());
    }

    public function test_refuses_a_word_too_long_or_already_there(): void
    {
        SiteReaction::factory()->create(['name' => 'わかる']);

        foreach (['わかる', 'わかる　', str_repeat('あ', 13), '  ', '　', "\u{200B}"] as $name) {
            Livewire::test(CreateSiteReaction::class)->fillForm(['name' => $name])->call('create')->assertHasFormErrors(['name']);
        }
    }

    public function test_creates_a_picture_and_replaces_its_file(): void
    {
        Livewire::test(CreateSiteReaction::class)
            ->fillForm(['kind' => 'picture'])
            ->fillForm(['name' => 'おにぎり', 'image' => $this->png()])
            ->call('create')
            ->assertHasNoFormErrors();

        $picture = SiteReaction::query()->where('kind', ReactionKind::Picture)->sole();
        $first = $picture->file;
        $this->assertSame('siteReaction', $first->related_entity_type);
        $this->assertNull($picture->color);

        Livewire::test(EditSiteReaction::class, ['record' => $picture->id])->fillForm(['name' => 'おむすび'])->call('save')->assertHasNoFormErrors();
        $this->assertSame($first->id, $picture->refresh()->file_id);

        Livewire::test(EditSiteReaction::class, ['record' => $picture->id])->fillForm(['image' => $this->png()])->call('save')->assertHasNoFormErrors();
        $this->assertNotSame($first->id, $picture->refresh()->file_id);
        $this->assertModelMissing($first);
    }

    public function test_an_emoji_offers_its_effect_and_switch_only(): void
    {
        $emoji = SiteReaction::query()->firstOrFail();

        Livewire::test(EditSiteReaction::class, ['record' => $emoji->id])
            ->assertFormFieldHidden('name')
            ->assertFormFieldHidden('color')
            ->assertActionHidden(DeleteAction::class)
            ->fillForm(['effect' => 'bounce'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([$emoji->name, ReactionEffect::Bounce], [$emoji->refresh()->name, $emoji->effect]);
    }

    public function test_the_switch_and_the_order_in_the_list_are_recorded(): void
    {
        $emoji = SiteReaction::query()->firstOrFail();
        $count = fn (): int => DB::table('admin_operations')->where('subject', 'site_reaction')->count();

        $list = Livewire::test(ListSiteReactions::class)->assertSuccessful()->call('updateTableColumnState', 'is_enabled', (string) $emoji->id, false);
        $this->assertFalse($emoji->refresh()->is_enabled);
        $this->assertSame(1, $count());

        $list->call('reorderTable', SiteReaction::query()->orderByDesc('sort_order')->pluck('id')->map(strval(...))->all());
        $this->assertSame($emoji->id, SiteReaction::query()->orderByDesc('sort_order')->value('id'));
        $this->assertSame(2, $count());
    }

    public function test_deleting_the_picture_on_the_files_page_takes_away_what_was_given(): void
    {
        $picture = SiteReaction::factory()->picture()->create();
        $post = TimelinePost::factory()->create();
        DB::table('reactions')->insert(['reactable_type' => $post->getMorphClass(), 'reactable_id' => $post->id, 'member_id' => Member::factory()->create()->id, 'emoji' => $picture->token()]);

        Livewire::test(ListFiles::class)->callTableAction(DeleteAction::class, $picture->file);

        $this->assertModelMissing($picture);
        $this->assertModelMissing($picture->file);
        $this->assertDatabaseCount('reactions', 0);
    }

    public function test_deletes_a_word(): void
    {
        $word = SiteReaction::factory()->create();

        Livewire::test(EditSiteReaction::class, ['record' => $word->id])->callAction(DeleteAction::class);

        $this->assertModelMissing($word);
    }

    private function png(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('a.png', ImageBytes::png(32, 32));
    }
}
