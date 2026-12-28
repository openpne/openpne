<?php

namespace Tests\Feature\Diary\Actions;

use App\Features\Diary\Actions\UpdateDiary;
use App\Features\Diary\Data\DiaryFormData;
use App\Features\Diary\Exceptions\DiaryActionException;
use App\Features\Diary\Exceptions\DiaryActionFailure;
use App\Files\ImageEdit;
use App\Models\Diary;
use App\Models\Member;
use App\Support\BodyFormat;
use App\Support\Visibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpdateDiaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_update_diary(): void
    {
        $owner = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $owner->getKey()]);
        $data = new DiaryFormData('New title', 'New body', Visibility::Private);

        app(UpdateDiary::class)($owner, $diary, $data, ImageEdit::none());

        $this->assertDatabaseHas('diaries', [
            'id' => $diary->getKey(),
            'title' => 'New title',
            'visibility' => Visibility::Private->value,
        ]);
    }

    public function test_applies_the_given_format_to_a_plain_row(): void
    {
        $owner = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $owner->getKey()]); // plain by default
        $data = new DiaryFormData('t', 'b', Visibility::Members, BodyFormat::Markdown);

        app(UpdateDiary::class)($owner, $diary, $data, ImageEdit::none());

        $this->assertSame(BodyFormat::Markdown, $diary->fresh()->format);
    }

    public function test_preserves_the_format_when_the_field_is_absent(): void
    {
        $owner = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $owner->getKey(), 'format' => BodyFormat::Markdown]);
        $data = new DiaryFormData('t', 'b', Visibility::Members); // format null

        app(UpdateDiary::class)($owner, $diary, $data, ImageEdit::none());

        $this->assertSame(BodyFormat::Markdown, $diary->fresh()->format);
    }

    public function test_cannot_change_an_op3_rows_format(): void
    {
        $owner = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $owner->getKey(), 'format' => BodyFormat::Op3]);
        $data = new DiaryFormData('t', 'b', Visibility::Members, BodyFormat::Markdown); // attempts a switch

        app(UpdateDiary::class)($owner, $diary, $data, ImageEdit::none());

        $this->assertSame(BodyFormat::Op3, $diary->fresh()->format);
    }

    public function test_non_owner_throws_not_author_and_leaves_db_unchanged(): void
    {
        [$owner, $other] = Member::factory()->count(2)->create()->all();
        $diary = Diary::factory()->create([
            'member_id' => $owner->getKey(),
            'title' => 'Original',
        ]);
        $data = new DiaryFormData('Hacked', 'body', Visibility::Members);

        try {
            app(UpdateDiary::class)($other, $diary, $data, ImageEdit::none());
            $this->fail('Expected DiaryActionException');
        } catch (DiaryActionException $e) {
            $this->assertSame(DiaryActionFailure::NotAuthor, $e->reason);
        }

        $this->assertDatabaseHas('diaries', ['id' => $diary->getKey(), 'title' => 'Original']);
    }

    /** Each page loads the diary before it waits for the other's save. */
    public function test_a_save_that_waited_for_another_stands_whole(): void
    {
        $owner = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $owner->getKey(), 'visibility' => Visibility::Private]);
        $waiting = $diary->fresh();

        app(UpdateDiary::class)($owner, $diary, new DiaryFormData('For the members', 'b', Visibility::Members), ImageEdit::none());
        app(UpdateDiary::class)($owner, $waiting, new DiaryFormData('Only for me', 'b', Visibility::Private), ImageEdit::none());

        $this->assertSame(['Only for me', Visibility::Private], [$diary->fresh()->title, $diary->fresh()->visibility]);
    }
}
