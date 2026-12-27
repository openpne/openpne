<?php

namespace Tests\Feature\Diary\Queries;

use App\Features\Diary\Events\DiaryCommentPosted;
use App\Listeners\Diary\NotifyDiaryCommentPosted;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Member;
use App\Notifications\CommentReason;
use App\Notifications\Diary\DiaryCommentedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ShapesAudience;
use Tests\TestCase;

class DiaryCommentNotificationRecipientsTest extends TestCase
{
    use RefreshDatabase;
    use ShapesAudience;

    private int $number = 0;

    private function comment(Diary $diary, Member $by): void
    {
        DiaryComment::factory()->create(['diary_id' => $diary->getKey(), 'member_id' => $by->getKey(), 'number' => ++$this->number]);
    }

    /** @return list<array{0: Member, 1: CommentReason}> */
    private function told(Diary $diary, Member $commenter): array
    {
        app(NotifyDiaryCommentPosted::class)->handle(new DiaryCommentPosted($diary, $diary->comments()->latest('id')->firstOrFail(), $commenter));

        return $this->toldInFeed(DiaryCommentedNotification::class);
    }

    public function test_the_owner_is_told_of_a_reply_and_the_other_commenters_of_a_related_one_once_each(): void
    {
        $owner = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $owner->getKey()]);
        $commenter = Member::factory()->create();
        $other = Member::factory()->create();
        $this->comment($diary, $other);
        $this->comment($diary, $other);
        $this->comment($diary, $owner);
        $this->comment($diary, $commenter);

        $recipients = $this->told($diary, $commenter);

        $this->assertSame(
            [[$owner->getKey(), CommentReason::Reply], [$other->getKey(), CommentReason::Related]],
            $this->reasonsOf($recipients),
        );
    }

    public function test_the_owner_commenting_on_their_own_diary_tells_only_the_others(): void
    {
        $owner = Member::factory()->create();
        $diary = Diary::factory()->create(['member_id' => $owner->getKey()]);
        $other = Member::factory()->create();
        $this->comment($diary, $other);

        $recipients = $this->told($diary, $owner);

        $this->assertSame([[$other->getKey(), CommentReason::Related]], $this->reasonsOf($recipients));
    }

    public function test_each_recipient_is_judged_as_of_now(): void
    {
        $owner = Member::factory()->create();
        $diary = Diary::factory()->friends()->create(['member_id' => $owner->getKey()]);
        $commenter = Member::factory()->create();
        $this->befriend($commenter, $owner);
        $friend = Member::factory()->create();
        $this->befriend($friend, $owner);
        $this->comment($diary, $friend);
        $unfriended = Member::factory()->create();
        $this->comment($diary, $unfriended);
        $banned = $this->banned();
        $this->befriend($banned, $owner);
        $this->comment($diary, $banned);
        $blocking = Member::factory()->create();
        $this->befriend($blocking, $owner);
        $this->block($blocking, $commenter);
        $this->comment($diary, $blocking);
        $shunned = Member::factory()->create();
        $this->befriend($shunned, $owner);
        $this->comment($diary, $shunned);
        $this->block($commenter, $shunned);
        $this->block($owner, $commenter);

        $recipients = $this->told($diary, $commenter);

        $this->assertSame([[$friend->getKey(), CommentReason::Related]], $this->reasonsOf($recipients));
    }

    public function test_a_block_on_a_member_keeps_their_ai_account_from_hearing_too(): void
    {
        $diary = Diary::factory()->create();
        $commenter = Member::factory()->create();
        $blocked = Member::factory()->create();
        $ai = Member::factory()->aiAccount($blocked)->create();
        $this->comment($diary, $ai);
        $this->assertContains((int) $ai->getKey(), $this->idsOf($this->told($diary, $commenter)));

        $this->block($commenter, $blocked);

        $this->assertNotContains((int) $ai->getKey(), $this->idsOf($this->told($diary, $commenter)));
    }

    /** What every member may read takes no look at who is a friend. */
    public function test_a_diary_open_to_all_members_asks_about_no_friendship(): void
    {
        $diary = Diary::factory()->create();
        $this->comment($diary, Member::factory()->create());

        $queries = $this->applicationQueryCounts(fn () => $this->told($diary, Member::factory()->create()));

        $this->assertSame([], array_filter(array_keys($queries), fn (string $sql): bool => str_contains($sql, 'friendships')));
    }
}
