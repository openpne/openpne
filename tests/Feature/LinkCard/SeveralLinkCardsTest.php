<?php

declare(strict_types=1);

namespace Tests\Feature\LinkCard;

use App\Features\Diary\Actions\UpdateDiary;
use App\Features\Diary\Data\DiaryFormData;
use App\Features\Polls\Actions\CreatePoll;
use App\Features\Polls\PollDraft;
use App\Files\FileStorage;
use App\Files\ImageEdit;
use App\Jobs\FetchLinkCard;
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
use App\Models\GroupMember;
use App\Models\GroupTopic;
use App\Models\LinkCard;
use App\Models\Member;
use App\Models\Poll;
use App\Support\BodyFormat;
use App\Support\LinkCardStatus;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Each line of a diary, topic or event that is only a URL has a card (docs/internals/link-cards.md, "Several cards in a long body"). */
class SeveralLinkCardsTest extends TestCase
{
    use RefreshDatabase;

    private const ONE = 'https://one.example/a';

    private const TWO = 'https://two.example/b';

    private const BODY = 'Before '.self::TWO."\n".self::ONE."\nBetween\n".self::TWO."\nAfter";

    private Member $author;

    private Member $reader;

    private Group $group;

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
        $this->card(self::ONE, 'About one');
        $this->card(self::TWO, 'About two');
    }

    /** @return array<string, array{CardContext}> */
    public static function kinds(): array
    {
        return ['diary' => [CardContext::Diary], 'topic' => [CardContext::Topic], 'event' => [CardContext::Event]];
    }

    #[DataProvider('kinds')]
    public function test_each_line_that_is_only_a_url_has_its_card_there(CardContext $kind): void
    {
        $record = $this->record($kind, self::BODY);

        $of = $this->attached($record, $this->reader);

        $this->assertSame([['Before '.self::TWO, null], [self::ONE, 'About one'], ['Between', null], [self::TWO, 'About two'], ['After', null]], $this->drawn($of));
        $this->assertNull($of['linkCard']);
        $this->assertSame(LinkCard::where('url', self::TWO)->value('id'), $record->fresh()?->link_card_id, 'the first link, as in a short body');
    }

    #[DataProvider('kinds')]
    public function test_the_author_takes_one_card_off_and_puts_it_back(CardContext $kind): void
    {
        $record = $this->record($kind, self::BODY);
        $address = route('linkCard.visibility', ['context' => $kind->value, 'record' => $record->getKey()]);
        $press = ['hidden' => true, 'link' => self::TWO];

        $this->actingAs($this->reader)->postJson($address, $press)->assertNotFound();
        $this->actingAs($this->author)->postJson($address, $press)
            ->assertOk()->assertExactJson(['linkCard' => null, 'linkCardControl' => ['url' => $address, 'link' => self::TWO, 'hidden' => true]]);
        $this->assertSame([['Before '.self::TWO, null], [self::ONE, 'About one'], ["Between\n".self::TWO."\nAfter", null]], $this->drawn($this->attached($record, $this->reader)));

        $this->postJson($address, ['hidden' => false, 'link' => self::TWO])->assertOk()->assertJsonPath('linkCard.title', 'About two');
        $this->assertContains([self::TWO, 'About two'], $this->drawn($this->attached($record, $this->reader)));
        $this->postJson($address, ['hidden' => true, 'link' => 'https://three.example/'])->assertConflict();
    }

    public function test_the_choice_outlives_an_edit_wherever_the_link_goes(): void
    {
        $diary = $this->record(CardContext::Diary, self::BODY);
        $this->hide($diary, self::TWO);

        $this->edit($diary, self::TWO."\nReworded\n".self::ONE);
        $this->assertSame([[self::TWO."\nReworded", null], [self::ONE, 'About one']], $this->drawn($this->attached($diary, $this->reader)));

        $this->edit($diary, 'Within words '.self::TWO);
        $this->assertNull($this->attached($diary, $this->reader)['linkCard']);
        $this->assertTrue($this->attached($diary, $this->author)['linkCardControl']['hidden'] ?? null);

        $this->edit($diary, "On its line again\n".self::TWO);
        $this->assertNull($this->attached($diary, $this->reader)['bodyParts']);

        $this->hide($diary, self::TWO, false);
        $this->edit($diary, "Once more\n".self::TWO);
        $this->assertContains([self::TWO, 'About two'], $this->drawn($this->attached($diary, $this->reader)));
    }

    /** @return array<string, array{string, string, list<string>}> the body, the link taken off, and the edits */
    public static function edits(): array
    {
        [$one, $two] = [self::ONE, self::TWO];

        return [
            'a line comes and goes beside a sentence' => ["See {$one} now", $one, ["See {$one} now\n{$two}", "See {$one} now"]],
            'from its line to a sentence beside another line, and back' => ["{$one}\n{$two}", $one, ["See {$one}\n{$two}", "{$one}\n{$two}"]],
            'both lines into sentences, and back' => ["{$one}\n{$two}", $two, ["See {$one} and {$two}", "{$one}\n{$two}"]],
            'out of the first ten, and back' => ["{$two}\n{$one}", $one, [implode("\n", array_map(static fn (int $i): string => "https://many.example/{$i}", range(1, 10)))."\n{$one}", "{$two}\n{$one}"]],
        ];
    }

    /** @param  list<string>  $edits */
    #[DataProvider('edits')]
    public function test_the_choice_outlives_every_edit_that_keeps_the_link(string $body, string $link, array $edits): void
    {
        $diary = $this->record(CardContext::Diary, $body);
        $this->hide($diary, $link);
        $title = $link === self::ONE ? 'About one' : 'About two';

        foreach ($edits as $edit) {
            $this->edit($diary, $edit);
            $this->assertStringNotContainsString($title, (string) json_encode($this->attached($diary, $this->reader)), $edit);
        }

        $this->hide($diary, $link, false);
        $this->edit($diary, 'Once more. '.$body);
        $this->edit($diary, $body);
        $this->assertStringContainsString($title, (string) json_encode($this->attached($diary, $this->reader)));
    }

    public function test_an_edit_shows_the_cards_of_the_lines_it_keeps_before_the_job_has_run(): void
    {
        $diary = $this->record(CardContext::Diary, self::BODY);
        // Not Queue::fake(), which would drop the job the press runs at once too.
        config(['queue.default' => 'dropped', 'queue.connections.dropped' => ['driver' => 'null']]);

        app(UpdateDiary::class)($this->author, $diary, new DiaryFormData('Title', "New words\n".self::ONE, Visibility::Open, BodyFormat::Plain), ImageEdit::none());

        $this->assertSame([['New words', null], [self::ONE, 'About one']], $this->drawn($this->attached($diary, $this->reader)));
        $this->assertNull($diary->fresh()?->link_card_synced_at);
        $this->actingAs($this->author)->postJson(route('linkCard.visibility', ['context' => 'diary', 'record' => $diary->getKey()]), ['hidden' => true, 'link' => self::ONE])->assertOk();
        $this->assertNull($this->attached($diary, $this->reader)['bodyParts']);
    }

    public function test_a_body_whose_links_are_all_within_words_keeps_its_one_card(): void
    {
        $diary = $this->record(CardContext::Diary, 'See '.self::TWO.' and '.self::ONE);

        $of = $this->attached($diary, $this->reader);
        $this->assertNull($of['bodyParts']);
        $this->assertSame('About two', $of['linkCard']['title']);
        $this->assertSame(0, DB::table('body_link_cards')->count());
    }

    public function test_a_comment_keeps_its_one_card(): void
    {
        $comment = DiaryComment::factory()->create(['member_id' => $this->author->getKey(), 'body' => self::ONE."\n".self::TWO]);
        $this->sync($comment);

        $of = $this->attached($comment, $this->reader);
        $this->assertSame('About one', $of['linkCard']['title']);
        $this->assertArrayNotHasKey('bodyParts', $of);
    }

    public function test_ten_cards_at_most_and_nothing_is_asked_of_the_other_sites(): void
    {
        Queue::fake();
        $urls = array_map(static fn (int $i): string => "https://many.example/{$i}", range(1, 14));
        $diary = $this->record(CardContext::Diary, implode("\n", [$urls[0], ...$urls]));

        $this->assertSame(array_slice($urls, 0, 10), $diary->linkCards()->orderBy('link_cards.id')->pluck('url')->all());
        Queue::assertPushed(FetchLinkCard::class, 10);
        $this->assertSame(10, LinkCard::where('url', 'like', 'https://many.example/%')->count());

        LinkCard::query()->update(['title' => 'Read', 'status' => LinkCardStatus::Ok]);
        $drawn = $this->drawn($this->attached($diary, $this->reader));
        $this->assertCount(10, array_filter(array_column($drawn, 1)));
        $this->assertSame(implode("\n", [$urls[0]]), $drawn[1][0], 'the same address again stays a link');
        $this->assertSame(implode("\n", array_slice($urls, 10)), $drawn[array_key_last($drawn)][0]);
    }

    public function test_one_taken_off_and_pushed_past_the_tenth_line_offers_no_way_back(): void
    {
        $diary = $this->record(CardContext::Diary, self::ONE);
        $this->hide($diary, self::ONE);
        $lines = implode("\n", array_map(fn (int $i): string => $this->card("https://new.example/{$i}", "New {$i}")->url, range(1, 10)));
        $this->edit($diary, $lines."\n".self::ONE);

        foreach ([true, false] as $hidden) {
            $of = $this->attached($diary, $this->author);
            $this->assertCount(10, array_filter(array_column($of['bodyParts'], 'linkCardControl')));
            $this->assertSame([self::ONE, null], $this->drawn($of)[10]);
            $this->hide($diary, self::ONE, ! $hidden);
        }

        $this->hide($diary, self::ONE);
        $this->edit($diary, self::ONE);
        $this->assertTrue($this->attached($diary, $this->author)['bodyParts'][0]['linkCardControl']['hidden'] ?? null);
    }

    public function test_a_card_with_nothing_to_show_leaves_its_line(): void
    {
        LinkCard::where('url', self::ONE)->update(['title' => null, 'status' => LinkCardStatus::Failed]);
        $diary = $this->record(CardContext::Diary, self::BODY);

        $this->assertSame([['Before '.self::TWO."\n".self::ONE."\nBetween", null], [self::TWO, 'About two'], ['After', null]], $this->drawn($this->attached($diary, $this->author)));
    }

    #[DataProvider('formats')]
    public function test_a_line_without_a_card_keeps_the_breaks_around_it(BodyFormat $format, string $expected): void
    {
        LinkCard::where('url', self::ONE)->update(['title' => null, 'status' => LinkCardStatus::Failed]);
        $diary = Diary::factory()->for($this->author)->create(['format' => $format, 'body' => "before\n\n".self::ONE."\n\nafter\n".self::TWO."\nend"]);
        $this->sync($diary);

        $parts = $this->attached($diary, $this->reader)['bodyParts'];
        $this->assertCount(3, $parts);
        $this->assertSame($expected, preg_replace(['/<a [^>]*>/', '#<span[^>]*></span></a>#', '/\s*<br ?\/?>\s*/'], ['', '', '|'], $parts[0]['body'].$parts[0]['bodyHtml']));
    }

    /** @return array<string, array{BodyFormat, string}> */
    public static function formats(): array
    {
        return [
            'plain' => [BodyFormat::Plain, "before\n\n".self::ONE."\n\nafter"],
            'op3' => [BodyFormat::Op3, 'before||'.self::ONE.'||after'],
            'markdown' => [BodyFormat::Markdown, "<p>before</p>\n<p>".self::ONE."</p>\n<p>after</p>"],
        ];
    }

    /** @return array<string, array{string}> */
    public static function linesWithoutACard(): array
    {
        return ['a site that did not answer' => [self::ONE], 'a page of this site with no card' => ['http://localhost/diary/new']];
    }

    #[DataProvider('linesWithoutACard')]
    public function test_a_line_without_a_card_costs_the_first_link_none(string $line): void
    {
        LinkCard::where('url', self::ONE)->update(['title' => null, 'status' => LinkCardStatus::Failed]);
        $diary = $this->record(CardContext::Diary, 'See '.self::TWO." first\n{$line}\nend");

        $of = $this->attached($diary, $this->reader);
        $this->assertNull($of['bodyParts']);
        $this->assertSame('About two', $of['linkCard']['title']);
    }

    public function test_the_first_links_card_does_not_come_when_the_last_line_loses_its_own(): void
    {
        $diary = $this->record(CardContext::Diary, 'See '.self::TWO." first\n".self::ONE);
        $this->assertNull($this->attached($diary, $this->reader)['linkCard']);

        $this->hide($diary, self::ONE);
        foreach ([$this->reader, $this->author] as $viewer) {
            $this->assertNull($this->attached($diary, $viewer)['linkCard']);
        }
    }

    public function test_a_view_fetches_the_cards_that_are_due_and_not_those_taken_off(): void
    {
        $diary = $this->record(CardContext::Diary, self::BODY);
        $this->hide($diary, self::TWO);
        LinkCard::query()->update(['expires_at' => now()->subDay()]);
        Queue::fake();

        app(LinkCardSync::class)->ensure($diary->fresh());

        Queue::assertPushed(FetchLinkCard::class, 1);
        Queue::assertPushed(FetchLinkCard::class, fn (FetchLinkCard $job): bool => $job->linkCardId === LinkCard::where('url', self::ONE)->value('id'));
    }

    public function test_the_picture_of_each_card_is_served_until_it_is_taken_off_or_its_line_goes(): void
    {
        Storage::fake('image_cache');
        $diary = $this->record(CardContext::Diary, self::BODY);
        foreach ([self::ONE, self::TWO] as $url) {
            $card = LinkCard::where('url', $url)->sole();
            $file = File::factory()->create(['type' => 'image/png', 'related_entity_type' => 'link_card', 'related_entity_id' => $card->getKey()]);
            $upload = UploadedFile::fake()->image('a.png', 40, 40);
            app(FileStorage::class)->writeStream($file, fopen($upload->getPathname(), 'rb'));
            $card->update(['image_file_id' => $file->getKey()]);
        }
        $pictures = array_values(array_filter(array_map(static fn (array $part): ?string => $part['linkCard']['imageUrl'] ?? null, $this->attached($diary, $this->reader)['bodyParts'])));
        $this->assertCount(2, array_unique($pictures));
        $this->actingAs($this->reader);
        $this->get($pictures[0])->assertOk();
        $this->get($pictures[1])->assertOk();

        $this->hide($diary, self::ONE);
        $this->actingAs($this->reader)->get($pictures[0])->assertNotFound();
        $this->get($pictures[1])->assertOk();

        DB::table('diaries')->update(['body' => 'Nothing now', 'link_card_id' => null, 'link_card_synced_at' => null]);
        $this->get($pictures[1])->assertNotFound();
    }

    public function test_a_video_plays_under_its_line_and_takes_its_cards_title(): void
    {
        $this->setSnsSetting(SnsSettingKey::YoutubeEmbedEnabled, true);
        $this->card('https://youtu.be/aaaaaaaaaaa', 'A song');
        $diary = $this->record(CardContext::Diary, "Hear\nhttps://youtu.be/aaaaaaaaaaa\nand https://youtu.be/bbbbbbbbbbb too");

        $of = $this->attached($diary, $this->author);
        $this->assertSame(["Hear\nhttps://youtu.be/aaaaaaaaaaa", '', 'and https://youtu.be/bbbbbbbbbbb too'], array_column($of['bodyParts'], 'body'));
        $this->assertSame([['aaaaaaaaaaa', 'A song']], array_map(static fn (array $video): array => [$video['id'], $video['title']], $of['bodyParts'][1]['videos']));
        $this->assertNull($of['bodyParts'][1]['linkCardControl']);
        $diary->update(['format' => BodyFormat::Op3]);
        $this->assertNull($this->attached($diary, $this->author)['bodyParts'][1]['bodyHtml']);
        $this->assertSame(['bbbbbbbbbbb'], array_column($of['videos'], 'id'));
    }

    /** @return array<string, array{string}> */
    public static function bodiesWithOneVideoTwice(): array
    {
        return [
            'at two lines' => ["Top\nhttps://youtu.be/aaaaaaaaaaa\nSolo\nhttps://youtu.be/aaaaaaaaaaa?t=90\nEnd"],
            'in a sentence and at a line' => ["See https://youtu.be/aaaaaaaaaaa first\nhttps://www.youtube.com/watch?v=aaaaaaaaaaa\nEnd"],
        ];
    }

    #[DataProvider('bodiesWithOneVideoTwice')]
    public function test_a_video_linked_twice_plays_once_and_has_no_card(string $body): void
    {
        $this->setSnsSetting(SnsSettingKey::YoutubeEmbedEnabled, true);
        foreach (['https://youtu.be/aaaaaaaaaaa', 'https://youtu.be/aaaaaaaaaaa?t=90', 'https://www.youtube.com/watch?v=aaaaaaaaaaa'] as $url) {
            $this->card($url, 'A song');
        }

        $of = $this->attached($this->record(CardContext::Diary, $body), $this->author);

        $places = [$of, ...$of['bodyParts']];
        $this->assertSame([['aaaaaaaaaaa', 'A song']], array_map(static fn (array $video): array => [$video['id'], $video['title']], array_merge(...array_column($places, 'videos'))));
        $this->assertSame([], array_filter([...array_column($places, 'linkCard'), ...array_column($places, 'linkCardControl')]));
    }

    public function test_a_linked_poll_stands_under_its_line_once(): void
    {
        $asked = $this->record(CardContext::Diary, 'When?');
        CreatePoll::in(tap($asked, fn (Model $diary) => $diary->wasRecentlyCreated = true), new PollDraft('When?', ['Today', 'Tomorrow']));
        $link = route('polls.show', Poll::query()->sole());
        $diary = $this->record(CardContext::Diary, "Vote:\n{$link}\nand again\n{$link}?from=mail");

        $of = $this->attached($diary, $this->reader);
        $this->assertSame(["Vote:\n{$link}", '', "and again\n{$link}?from=mail"], array_slice(array_column($of['bodyParts'], 'body'), 0, 3));
        $this->assertSame(['When?'], array_column(array_filter(array_column($of['bodyParts'], 'linkedPoll')), 'question'));
        $this->assertNull($of['linkedPoll']);

        // Asked in the same post, it is there already.
        $asked->update(['body' => "When?\n{$link}"]);
        $this->sync($asked);
        $of = $this->attached($asked, $this->reader);
        $this->assertSame([], array_filter(array_column($of['bodyParts'] ?? [], 'linkedPoll')));
        $this->assertSame('When?', $of['poll']['question']);
    }

    public function test_a_press_to_show_survives_an_edit_saved_in_its_midst(): void
    {
        $diary = $this->record(CardContext::Diary, self::ONE);
        $this->hide($diary, self::ONE);
        // As an edit leaves the row until its job has run, saved once the press has read it.
        $edited = false;
        DB::listen(static function (QueryExecuted $query) use (&$edited): void {
            if (! $edited && str_starts_with($query->sql, 'update') && str_contains($query->sql, 'body_link_cards')) {
                $edited = true;
                DB::table('diaries')->update(['body' => self::ONE."\nMore", 'link_card_id' => null, 'link_card_synced_at' => null]);
            }
        });

        $this->hide($diary, self::ONE, false);
        $this->assertTrue($edited);
        $this->sync($diary->refresh());

        $this->assertSame([[self::ONE, 'About one'], ['More', null]], array_map(static fn (array $part): array => [$part[0] === '' ? self::ONE : $part[0], $part[1]], $this->drawn($this->attached($diary, $this->reader))));
    }

    public function test_a_body_examined_before_keeps_its_card_until_it_is_read_again(): void
    {
        $two = LinkCard::where('url', self::TWO)->sole();
        $diary = Diary::factory()->for($this->author)->create(['body' => self::BODY, 'link_card_id' => $two->getKey(), 'hidden_link_card_id' => $two->getKey(), 'link_card_synced_at' => null]);

        $this->assertNull($this->attached($diary, $this->reader)['bodyParts']);
        $this->assertTrue($this->attached($diary, $this->author)['bodyParts'][1]['linkCardControl']['hidden']);

        $this->sync($diary);
        $this->assertSame([self::ONE => 0, self::TWO => 1], $diary->linkCards()->get()->mapWithKeys(fn (LinkCard $card): array => [$card->url => (int) $card->pivot->is_hidden])->all());
        $this->assertSame(['About one'], array_values(array_filter(array_column($this->drawn($this->attached($diary, $this->reader)), 1))));
    }

    public function test_the_cards_go_with_their_body_and_stay_while_it_stands(): void
    {
        $diary = $this->record(CardContext::Diary, self::BODY);
        LinkCard::query()->update(['updated_at' => now()->subMonth()]);

        $this->artisan('openpne:prune-link-cards')->assertSuccessful();
        $this->assertSame(2, LinkCard::count());

        $diary->delete();
        $this->assertSame(0, DB::table('body_link_cards')->count());
        $this->artisan('openpne:prune-link-cards')->assertSuccessful();
        $this->assertSame(0, LinkCard::count());
    }

    #[DataProvider('kinds')]
    public function test_classic_draws_each_card_at_its_line_with_a_form_of_its_own(CardContext $kind): void
    {
        config(['openpne.surface_mode' => 'classic_default']);
        $record = $this->record($kind, self::BODY);
        $page = match ($kind) {
            CardContext::Diary => route('diary.show', $record),
            CardContext::Topic => route('group.topics.show', $record),
            default => route('group.events.show', $record),
        };

        $this->actingAs($this->reader)->get($page)->assertSeeInOrder(['Before', 'About one', 'Between', 'About two', 'After'])->assertDontSee('Hide link preview');
        $this->actingAs($this->author)->from($page)->post(route('linkCard.visibility', ['context' => $kind->value, 'record' => $record->getKey()]), ['hidden' => '1', 'link' => self::ONE])->assertRedirect($page);
        $this->get($page)->assertDontSee('About one')->assertSeeInOrder(['Before', self::ONE, 'Show link preview', 'Between', 'About two', 'Hide link preview', 'After']);
    }

    public function test_more_cards_cost_no_more_queries(): void
    {
        $few = $this->record(CardContext::Diary, self::BODY);
        $urls = array_map(static fn (int $i): string => "https://many.example/{$i}", range(1, 10));
        array_walk($urls, fn (string $url) => $this->card($url, 'Many'));
        $many = $this->record(CardContext::Diary, implode("\n", $urls));
        $this->actingAs($this->author)->get("/diary/{$few->getKey()}")->assertOk();

        $this->assertSame(
            array_sum($this->applicationQueryCounts(fn () => $this->get("/diary/{$few->getKey()}")->assertOk())),
            array_sum($this->applicationQueryCounts(fn () => $this->get("/diary/{$many->getKey()}")->assertOk())),
        );
    }

    private function card(string $url, string $title): LinkCard
    {
        $normalized = (string) LinkUrl::normalize($url);

        return LinkCard::factory()->create(['url' => $normalized, 'url_hash' => LinkUrl::hash($normalized), 'title' => $title]);
    }

    private function record(CardContext $kind, string $body): Model
    {
        $its = ['member_id' => $this->author->getKey(), 'body' => $body];
        $record = match ($kind) {
            CardContext::Diary => Diary::factory()->create($its + ['visibility' => Visibility::Open]),
            CardContext::Topic => GroupTopic::factory()->create($its + ['group_id' => $this->group->getKey()]),
            default => GroupEvent::factory()->create($its + ['group_id' => $this->group->getKey()]),
        };
        $this->sync($record);

        return $record->refresh();
    }

    private function sync(Model $record): void
    {
        app()->call([new SyncLinkCard($record::class, (int) $record->getKey()), 'handle']);
    }

    private function edit(Diary $diary, string $body): void
    {
        $diary->refresh()->fill(['body' => $body])->clearLinkCardIfBodyChanged();
        $diary->save();
        $this->sync($diary);
    }

    private function hide(Diary $diary, string $link, bool $hidden = true): void
    {
        $this->actingAs($this->author)->postJson(route('linkCard.visibility', ['context' => 'diary', 'record' => $diary->getKey()]), ['hidden' => $hidden, 'link' => $link])->assertOk();
    }

    /** @return array<string, mixed> */
    private function attached(Model $record, ?Member $viewer): array
    {
        return BodyAttachments::for($record->fresh() ?? $record, $viewer);
    }

    /**
     * @param  array<string, mixed>  $of
     * @return list<array{string, string|null}> each part's words and its card's title
     */
    private function drawn(array $of): array
    {
        return array_map(static fn (array $part): array => [$part['body'], $part['linkCard']['title'] ?? null], $of['bodyParts']);
    }
}
