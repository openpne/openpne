<?php

declare(strict_types=1);

namespace Tests\Feature\Diary;

use App\Features\Diary\DiaryTitle;
use App\Features\Diary\Serializers\DiarySerializer;
use App\Features\Notifications\NotificationPreview;
use App\Filament\Resources\Diaries\DiaryResource;
use App\Filament\Resources\Diaries\Pages\ListDiaries;
use App\Filament\Resources\DiaryComments\Pages\ListDiaryComments;
use App\LinkCard\InternalCardTarget;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Notifications\CommentReason;
use App\Notifications\Diary\DiaryCommentedNotification;
use App\Notifications\Diary\DiaryPostedNotification;
use App\Support\BodyFormat;
use App\Support\SnsSettingKey;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** An entry posted without a title is named by the opening of its body wherever an entry is named (docs/internals/diary.md, "A title is optional"). */
class UntitledDiaryTest extends TestCase
{
    use RefreshDatabase;

    private const BODY = "Soup for lunch\nand bread";

    private const OPENING = 'Soup for lunch and bread';

    private function write(Member $author, string $title = '', string $body = self::BODY, string $format = 'plain'): Diary
    {
        $this->actingAs($author)->post('/diary/create', ['title' => $title, 'body' => $body, 'visibility' => '1', 'format' => $format])
            ->assertSessionHasNoErrors()->assertRedirect();

        return Diary::latest('id')->firstOrFail();
    }

    public function test_an_entry_is_posted_without_a_title_or_with_a_blank_one(): void
    {
        $author = Member::factory()->create();

        $this->assertSame('', $this->write($author)->title);
        $this->assertSame('', $this->write($author, " \u{3000} ")->title);
    }

    public function test_an_edit_clears_the_title_but_not_by_leaving_the_field_out(): void
    {
        $author = Member::factory()->create();
        $diary = $this->write($author, 'Lunch');

        $this->post("/diary/update/{$diary->getKey()}", ['body' => 'x', 'visibility' => '1'])->assertSessionHasErrors('title');
        $this->assertSame('Lunch', $diary->fresh()->title);

        $this->post("/diary/update/{$diary->getKey()}", ['title' => '', 'body' => 'x', 'visibility' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('', $diary->fresh()->title);
    }

    public function test_a_refused_edit_gives_back_the_cleared_title(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, 'classic_only');
        $author = Member::factory()->create();
        $diary = $this->write($author, 'Lunch');
        $edit = "/diary/edit/{$diary->getKey()}";

        $this->from($edit)->followingRedirects()
            ->post("/diary/update/{$diary->getKey()}", ['title' => '', 'body' => '', 'visibility' => '1'])
            ->assertOk()
            ->assertSee('id="diary_title" name="title" value="">', false);
    }

    public function test_the_label_has_words_whatever_was_stored(): void
    {
        $author = Member::factory()->create();

        $this->assertSame(self::OPENING, DiaryTitle::label($this->write($author)));
        $this->assertSame('bold text', DiaryTitle::label($this->write($author, body: '**bold** text', format: 'markdown')));
        $this->assertSame('Untitled', DiaryTitle::label($this->write($author, body: '---', format: 'markdown')));

        // OpenPNE 3 stored a title of full-width spaces as it was typed.
        $migrated = Diary::factory()->create(['title' => "\u{3000}", 'body' => '<op:b>Old</op:b> words', 'format' => BodyFormat::Op3]);
        $this->assertSame('Old words', DiaryTitle::label($migrated));
        $this->assertSame('', DiaryTitle::own($migrated));

        $migrated->body = str_repeat("\u{3000}", 60).'Late words';
        $this->assertSame('Late words', DiaryTitle::label($migrated));
    }

    public function test_modern_rows_carry_the_opening_once(): void
    {
        $row = DiarySerializer::summary($this->write(Member::factory()->create()));

        $this->assertSame(['', self::OPENING, ''], [$row['title'], $row['label'], $row['excerpt']]);
    }

    public function test_classic_names_the_entry_by_its_opening_and_draws_no_empty_heading(): void
    {
        $this->setSnsSetting(SnsSettingKey::SurfaceMode, 'classic_only');
        $author = Member::factory()->create();
        $diary = $this->write($author);

        $this->get("/diary/listMember/{$author->getKey()}")->assertOk()->assertSee(self::OPENING.' (0)');
        $this->get("/diary/deleteConfirm/{$diary->getKey()}")->assertOk()->assertSee('Delete "'.self::OPENING.'"?');
        $this->get("/diary/{$diary->getKey()}")->assertOk()
            ->assertSee('<title>'.self::OPENING.' |', false)
            ->assertDontSee('<p class="heading"></p>', false)
            ->assertDontSee('<p class="heading">'.self::OPENING, false);
    }

    public function test_the_mails_name_the_entry_in_the_subject_and_quote_the_body_once(): void
    {
        [$author, $reader] = Member::factory()->count(2)->create()->all();
        $diary = $this->write($author);
        $comment = DiaryComment::factory()->create(['diary_id' => $diary->getKey(), 'member_id' => $reader->getKey()]);

        foreach (['en' => 'posted a new diary.', 'ja' => 'さんが新しい日記を投稿しました。'] as $locale => $opening) {
            app()->setLocale($locale);
            $posted = (new DiaryPostedNotification($diary, $author, ['mail']))->toMail($reader);
            $commented = (new DiaryCommentedNotification($reader, $diary, $comment, CommentReason::Reply))->toMail($author);

            $this->assertStringContainsString(self::OPENING, $posted->subject);
            $this->assertStringContainsString(self::OPENING, $commented->subject);
            $this->assertStringContainsString($opening."\n\n".self::BODY."\n\n", $this->renderMailText($posted));
        }
    }

    public function test_a_queued_comment_mail_is_dropped_for_a_reader_the_entry_was_closed_to(): void
    {
        [$author, $reader] = Member::factory()->count(2)->create()->all();
        $diary = $this->write($author);
        $comment = DiaryComment::factory()->create(['diary_id' => $diary->getKey()]);
        $related = new DiaryCommentedNotification($comment->member, $diary, $comment, CommentReason::Related);

        $this->assertTrue($related->shouldSend($reader, 'mail'));

        $this->post("/diary/update/{$diary->getKey()}", ['title' => '', 'body' => 'Only for me', 'visibility' => '3'])->assertSessionHasNoErrors();
        $queued = unserialize(serialize($related));

        $this->assertFalse($queued->shouldSend($reader, 'mail'));
        $this->assertTrue($queued->shouldSend($author, 'mail'));
    }

    public function test_the_notification_row_shows_the_opening_on_one_line(): void
    {
        [$author, $reader] = Member::factory()->count(2)->create()->all();
        $this->write($author);

        $row = $reader->notifications()->sole();
        $preview = NotificationPreview::for($row->data, $reader);

        $this->assertSame(self::OPENING, $preview->excerpt());
    }

    public function test_a_link_card_is_titled_by_the_opening_and_does_not_repeat_it(): void
    {
        $content = InternalCardTarget::Diary->content($this->write(Member::factory()->create())->load('images'));

        $this->assertSame([self::OPENING, null], [$content['title'], $content['description']]);
    }

    public function test_the_timeline_line_does_not_store_the_words_of_the_body(): void
    {
        $this->setSnsSetting(SnsSettingKey::DiaryAutoTimelinePost, true);
        config(['openpne.site_locale' => 'ja']);

        $diary = $this->write(Member::factory()->create());

        $this->assertSame("[日記] 無題\n".route('diary.show', $diary), TimelinePost::sole()->body);
    }

    public function test_the_admin_lists_name_the_entry_and_link_a_comment_to_it(): void
    {
        $diary = $this->write(Member::factory()->create());
        $comment = DiaryComment::factory()->create(['diary_id' => $diary->getKey()]);

        Filament::setCurrentPanel('admin');
        $this->actingAsAdmin();

        Livewire::test(ListDiaries::class)->assertTableColumnStateSet('title', self::OPENING, $diary);
        // Newer entries, enough to push it off the first page of an unfiltered list.
        Diary::factory()->count(11)->create(['title' => 'Bread', 'body' => 'Nothing else']);

        Livewire::test(ListDiaryComments::class)
            ->assertTableColumnStateSet('diary.title', self::OPENING, $comment)
            ->searchTable('Soup')
            ->assertCanSeeTableRecords([$comment])
            ->assertSee($url = DiaryResource::getUrl('index', ['search' => self::OPENING]));

        $this->get($url)->assertOk()->assertSee(self::OPENING);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        Livewire::withQueryParams($query)->test(ListDiaries::class)->assertCanSeeTableRecords([$diary])->assertCountTableRecords(1);
    }
}
