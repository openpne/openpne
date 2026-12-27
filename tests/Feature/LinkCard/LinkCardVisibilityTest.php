<?php

declare(strict_types=1);

namespace Tests\Feature\LinkCard;

use App\Files\FileStorage;
use App\Jobs\SyncLinkCard;
use App\LinkCard\BodyAttachments;
use App\LinkCard\CardContext;
use App\LinkCard\LinkCardSync;
use App\LinkCard\LinkUrl;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupEvent;
use App\Models\GroupEventComment;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\GroupTopicComment;
use App\Models\LinkCard;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\Feature;
use App\Support\LinkCardStatus;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** The author takes the card off a body, or puts it back. */
class LinkCardVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://www.example.com/article';

    private Member $author;

    private Member $reader;

    private Group $group;

    private LinkCard $card;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setSnsSetting(SnsSettingKey::LinkCardEnabled, true);
        $this->author = Member::factory()->create();
        $this->reader = Member::factory()->create();
        $this->group = Group::factory()->create();
        foreach ([$this->author, $this->reader] as $member) {
            GroupMember::factory()->for($this->group)->for($member)->create();
        }
        $this->card = $this->cardOf(self::URL, 'The linked article');
    }

    /** @return array<string, array{CardContext}> */
    public static function kinds(): array
    {
        return array_combine(array_column(CardContext::cases(), 'value'), array_map(static fn (CardContext $kind): array => [$kind], CardContext::cases()));
    }

    #[DataProvider('kinds')]
    public function test_the_author_takes_the_card_off_for_everyone_and_puts_it_back(CardContext $kind): void
    {
        $record = $this->record($kind);
        $another = $this->record($kind);
        $updatedAt = $record->fresh()?->getAttribute('updated_at');
        $this->travel(5)->minutes();

        $this->assertSame(['url' => $this->address($kind, $record), 'link' => self::URL, 'hidden' => false], $this->attached($record, $this->author)['linkCardControl']);

        $this->actingAs($this->author)->postJson($this->address($kind, $record), ['hidden' => true, 'link' => self::URL])
            ->assertOk()->assertExactJson(['linkCard' => null, 'linkCardControl' => ['url' => $this->address($kind, $record), 'link' => self::URL, 'hidden' => true]]);
        foreach ([$this->author, $this->reader, null] as $viewer) {
            $this->assertNull($this->attached($record, $viewer)['linkCard']);
        }
        $this->assertNotNull($this->attached($another, $this->reader)['linkCard'], 'the same link elsewhere keeps its card');
        $this->assertEquals($updatedAt, $record->fresh()?->getAttribute('updated_at'));

        $this->postJson($this->address($kind, $record), ['hidden' => false, 'link' => self::URL])
            ->assertOk()->assertJsonPath('linkCard.title', 'The linked article')->assertJsonPath('linkCardControl.hidden', false);
        $this->assertNotNull($this->attached($record, $this->reader)['linkCard']);
    }

    #[DataProvider('kinds')]
    public function test_nobody_else_has_the_control_or_may_use_it(CardContext $kind): void
    {
        $record = $this->record($kind);

        $this->postJson($this->address($kind, $record), ['hidden' => true, 'link' => self::URL])->assertUnauthorized();
        $this->assertNull($this->attached($record, $this->reader)['linkCardControl']);
        $this->assertNull($this->attached($record, null)['linkCardControl']);
        $this->actingAs($this->reader)->postJson($this->address($kind, $record), ['hidden' => true, 'link' => self::URL])->assertNotFound();

        $this->assertNull($record->fresh()?->getAttribute('hidden_link_card_id'));
    }

    public function test_an_author_who_may_no_longer_read_the_place_is_refused(): void
    {
        $comment = $this->record(CardContext::DiaryComment);
        Diary::query()->update(['visibility' => Visibility::Private]);

        $this->actingAs($this->author)->postJson($this->address(CardContext::DiaryComment, $comment), ['hidden' => true, 'link' => self::URL])->assertNotFound();
    }

    public function test_a_unit_switched_off_an_unknown_kind_and_a_missing_choice_are_refused(): void
    {
        $diary = $this->record(CardContext::Diary);
        $address = $this->address(CardContext::Diary, $diary);

        $this->actingAs($this->author)->postJson('/linkCardVisibility/member/1', ['hidden' => true, 'link' => self::URL])->assertNotFound();
        $this->postJson($address)->assertUnprocessable();
        $this->setSnsSetting(Feature::Diary->settingKey(), false);
        $this->postJson($address, ['hidden' => true, 'link' => self::URL])->assertNotFound();
    }

    public function test_the_choice_outlives_an_edit_that_keeps_the_link_and_not_one_that_changes_it(): void
    {
        $other = $this->cardOf('https://www.example.com/other', 'Another article');
        $diary = $this->record(CardContext::Diary);
        $this->actingAs($this->author)->postJson($this->address(CardContext::Diary, $diary), ['hidden' => true, 'link' => self::URL]);

        $this->edit($diary, 'Reworded, '.self::URL);
        $this->assertSame($this->card->getKey(), $diary->fresh()?->link_card_id);
        $this->assertNull($this->attached($diary, $this->reader)['linkCard']);
        $this->assertTrue($this->attached($diary, $this->author)['linkCardControl']['hidden'] ?? null);

        $this->edit($diary, 'Now '.$other->url);
        $this->assertSame('Another article', $this->attached($diary, $this->reader)['linkCard']['title'] ?? null);
        $this->assertFalse($this->attached($diary, $this->author)['linkCardControl']['hidden'] ?? null);
    }

    public function test_a_press_before_the_job_has_read_the_edit_holds(): void
    {
        $diary = $this->record(CardContext::Diary);
        $address = $this->address(CardContext::Diary, $diary);
        $this->write($diary, 'Reworded, '.self::URL);

        $this->actingAs($this->author)->postJson($address, ['hidden' => true, 'link' => self::URL])
            ->assertOk()->assertJsonPath('linkCardControl.hidden', true);
        $this->write($diary, 'Once more, '.self::URL);
        $this->postJson($address, ['hidden' => true, 'link' => self::URL])->assertOk();

        SyncLinkCard::dispatchSync(Diary::class, $diary->getKey());
        $this->assertNull($this->attached($diary, $this->reader)['linkCard']);
    }

    public function test_a_page_drawn_before_the_link_changed_takes_no_other_card_off(): void
    {
        $diary = $this->record(CardContext::Diary, $this->cardOf('https://www.example.com/other', 'Another article'));
        $address = $this->address(CardContext::Diary, $diary);

        $this->actingAs($this->author)->postJson($address, ['hidden' => true, 'link' => self::URL])->assertConflict();
        $this->from(url('/diary'))->post($address, ['hidden' => '1', 'link' => self::URL])->assertRedirect('/diary')->assertSessionHas('error');

        $this->assertNotNull($this->attached($diary, $this->reader)['linkCard']);
    }

    public function test_a_talk_that_could_not_be_told_keeps_the_card(): void
    {
        $message = $this->record(CardContext::Talk);
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'reactions_version')) {
                throw new RuntimeException('lost');
            }
        });

        $this->actingAs($this->author)->postJson($this->address(CardContext::Talk, $message), ['hidden' => true, 'link' => self::URL])->assertServerError();

        $this->assertNull($message->fresh()?->getAttribute('hidden_link_card_id'));
    }

    public function test_a_card_taken_off_is_not_fetched_again(): void
    {
        $diary = $this->record(CardContext::Diary);
        $this->card->update(['expires_at' => now()->subDay()]);
        Queue::fake();

        $diary->forceFill(['hidden_link_card_id' => $this->card->getKey()])->save();
        app(LinkCardSync::class)->ensure($diary->fresh());
        $this->edit($diary, 'Reworded, '.self::URL);
        Queue::assertNothingPushed();

        $diary->forceFill(['hidden_link_card_id' => null])->save();
        app(LinkCardSync::class)->ensure($diary->fresh());
        Queue::assertCount(1);
    }

    public function test_a_card_with_nothing_to_show_offers_no_way_back(): void
    {
        $diary = $this->record(CardContext::Diary);
        $diary->forceFill(['hidden_link_card_id' => $this->card->getKey()])->save();
        $this->card->update(['title' => null, 'description' => null]);

        $this->assertNull($this->attached($diary, $this->author)['linkCardControl']);
    }

    public function test_the_picture_of_a_card_taken_off_is_refused(): void
    {
        Storage::fake('image_cache');
        $file = File::factory()->create(['type' => 'image/png', 'related_entity_type' => 'link_card', 'related_entity_id' => $this->card->getKey()]);
        $upload = UploadedFile::fake()->image('a.png', 40, 40);
        app(FileStorage::class)->writeStream($file, fopen($upload->getPathname(), 'rb'));
        $this->card->update(['image_file_id' => $file->getKey()]);
        $diary = $this->record(CardContext::Diary);
        $picture = (string) $this->attached($diary, $this->reader)['linkCard']['imageUrl'];
        $this->actingAs($this->reader)->get($picture)->assertOk();

        $diary->forceFill(['hidden_link_card_id' => $this->card->getKey()])->save();
        $this->get($picture)->assertNotFound();
    }

    public function test_a_video_has_no_control(): void
    {
        $this->setSnsSetting(SnsSettingKey::YoutubeEmbedEnabled, true);
        $url = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';
        $diary = $this->record(CardContext::Diary, $this->cardOf($url, 'A video'));

        $attached = $this->attached($diary, $this->author);
        $this->assertSame('A video', $attached['videos'][0]['title'] ?? null);
        $this->assertNull($attached['linkCardControl']);

        // Taken off while videos were not played here.
        $diary->forceFill(['hidden_link_card_id' => $diary->getAttribute('link_card_id')])->save();
        $this->assertNull($this->attached($diary, $this->author)['linkCardControl']);
    }

    public function test_readers_with_the_talk_open_are_told(): void
    {
        $message = $this->record(CardContext::Talk);

        $this->actingAs($this->author)->postJson($this->address(CardContext::Talk, $message), ['hidden' => true, 'link' => self::URL])->assertOk();

        $this->assertNotNull($message->fresh()?->reactions_version);
    }

    public function test_the_classic_form_works_without_a_script(): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $diary = $this->record(CardContext::Diary);
        $page = route('diary.show', $diary);
        $address = $this->address(CardContext::Diary, $diary);

        $this->actingAs($this->reader)->get($page)->assertSee('The linked article')->assertDontSee($address);
        $this->actingAs($this->author)->get($page)->assertSee($address)->assertSee('Hide link preview');

        $this->from($page)->post($address, ['hidden' => '1', 'link' => self::URL])->assertRedirect($page)->assertSessionHas('status', 'Link preview hidden.');
        $this->get($page)->assertDontSee('The linked article')->assertSee('Show link preview');

        $this->from($page)->post($address, ['hidden' => '0', 'link' => self::URL])->assertRedirect($page);
        $this->get($page)->assertSee('The linked article');
    }

    private function cardOf(string $url, string $title): LinkCard
    {
        $normalized = LinkUrl::normalize($url);

        return LinkCard::factory()->create([
            'url' => $normalized, 'url_hash' => LinkUrl::hash((string) $normalized), 'title' => $title, 'status' => LinkCardStatus::Ok,
            'fetched_at' => now(), 'expires_at' => now()->addDays(7), 'next_attempt_at' => null,
        ]);
    }

    private function record(CardContext $kind, ?LinkCard $card = null): Model
    {
        $card ??= $this->card;
        $its = ['member_id' => $this->author->getKey(), 'body' => 'Read '.$card->url, 'link_card_id' => $card->getKey(), 'link_card_synced_at' => now()];
        $inGroup = $its + ['group_id' => $this->group->getKey()];

        return match ($kind) {
            CardContext::Diary => Diary::factory()->create($its + ['visibility' => Visibility::Open]),
            CardContext::TimelinePost => TimelinePost::factory()->create($its + ['visibility' => Visibility::Open]),
            CardContext::Topic => GroupTopic::factory()->create($inGroup),
            CardContext::Event => GroupEvent::factory()->create($inGroup),
            CardContext::Talk => GroupMessage::factory()->create($inGroup),
            CardContext::DiaryComment => DiaryComment::factory()->create($its + ['diary_id' => Diary::factory()->create(['visibility' => Visibility::Open])->getKey()]),
            CardContext::TopicComment => GroupTopicComment::factory()->create($its + ['group_topic_id' => GroupTopic::factory()->create(['group_id' => $this->group->getKey()])->getKey()]),
            CardContext::EventComment => GroupEventComment::factory()->create($its + ['group_event_id' => GroupEvent::factory()->create(['group_id' => $this->group->getKey()])->getKey()]),
        };
    }

    private function address(CardContext $kind, Model $record): string
    {
        return route('linkCard.visibility', ['context' => $kind->value, 'record' => $record->getKey()]);
    }

    /** @return array<string, mixed> */
    private function attached(Model $record, ?Member $viewer): array
    {
        return BodyAttachments::for($record->fresh() ?? $record, $viewer);
    }

    private function edit(Diary $diary, string $body): void
    {
        $this->write($diary, $body);
        app()->call([new SyncLinkCard(Diary::class, (int) $diary->getKey()), 'handle']);
    }

    /** As every edit leaves the row until the job has run. */
    private function write(Diary $diary, string $body): void
    {
        DB::table('diaries')->where('id', $diary->getKey())->update(['body' => $body, 'link_card_id' => null, 'link_card_synced_at' => null]);
    }
}
