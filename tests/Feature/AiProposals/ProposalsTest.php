<?php

declare(strict_types=1);

namespace Tests\Feature\AiProposals;

use App\Admin\AiProposals\ProposalsScreen;
use App\Features\AiProposals\Actions\ApproveProposal;
use App\Features\AiProposals\Actions\LetPropose;
use App\Features\AiProposals\Actions\MakeProposal;
use App\Features\AiProposals\DecisionResult;
use App\Features\AiProposals\ProposalAction;
use App\Features\AiProposals\ProposalCategory;
use App\Features\AiProposals\ProposalLeave;
use App\Features\AiProposals\ProposalRefused;
use App\Features\AiProposals\ProposalState;
use App\Features\AiProposals\ProposedPost;
use App\Features\AiProposals\Standing;
use App\Features\GroupTopic\TopicReadAccess;
use App\Features\Member\Actions\WithdrawMember;
use App\Features\Post\Actions\DeletePost;
use App\Mcp\PostKind;
use App\Models\AiProposal;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\GroupMessage;
use App\Models\GroupTopic;
use App\Models\Member;
use App\Models\TimelinePost;
use App\Support\SnsSettingKey;
use App\Support\Visibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** docs/internals/ai-proposals.md, "What a proposal needs", "The decision" and "The screen". */
class ProposalsTest extends TestCase
{
    use RefreshDatabase;

    private Member $admin;

    private Member $ai;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([SnsSettingKey::FeatureMcpEnabled, SnsSettingKey::FeatureGroupTalkEnabled] as $key) {
            $this->setSnsSetting($key, true);
        }
        $this->admin = $this->createAdmin();
        $this->ai = Member::factory()->aiAccount()->create(['name' => 'Watcher']);
        $this->ai->forceFill(['proposes_since' => now()])->save();
        $this->withoutVite()->actingAsAdmin($this->admin);
    }

    private function diary(array $attributes = []): Diary
    {
        return Diary::factory()->create($attributes + ['visibility' => Visibility::Members, 'title' => 'Sale', 'body' => 'Buy pills now']);
    }

    /** @param  list<Model>|Model  $records */
    private function propose(Model|array $records, PostKind $kind = PostKind::Diary, ?int $memberId = null, ?string $quote = null): AiProposal
    {
        return app(MakeProposal::class)(
            $this->ai,
            $memberId === null ? ProposalAction::DeletePost : ProposalAction::StopLogin,
            array_map(static fn (Model $record): array => ['type' => $kind, 'id' => (int) $record->getKey(), 'quote' => $quote], is_array($records) ? $records : [$records]),
            $memberId,
            ProposalCategory::Spam,
            'It only sells things.',
        );
    }

    private function shown(AiProposal $proposal): string
    {
        return Standing::of($proposal->fresh(), $this->admin)->digest();
    }

    private function approve(AiProposal $proposal, ?string $shown = null): TestResponse
    {
        return $this->from('/admin/proposals')->post("/admin/proposals/{$proposal->id}/approve", ['shown' => $shown ?? $this->shown($proposal)]);
    }

    private function refusal(callable $propose): string
    {
        try {
            $propose();
        } catch (ProposalRefused $refused) {
            return $refused->getMessage();
        }
        $this->fail('The proposal was taken.');
    }

    /** @return array<string, array{PostKind}> */
    public static function kinds(): array
    {
        return ['diary' => [PostKind::Diary], 'diary comment' => [PostKind::DiaryComment], 'timeline post' => [PostKind::TimelinePost], 'talk message' => [PostKind::TalkMessage]];
    }

    #[DataProvider('kinds')]
    public function test_an_approval_deletes_the_post_and_is_recorded_as_the_administrators(PostKind $kind): void
    {
        $record = match ($kind) {
            PostKind::Diary => $this->diary(),
            PostKind::DiaryComment => DiaryComment::factory()->create(['diary_id' => $this->diary()->id]),
            PostKind::TimelinePost => TimelinePost::factory()->create(['visibility' => Visibility::Members]),
            PostKind::TalkMessage => GroupMessage::factory()->create(['group_id' => Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone])->id]),
        };
        $proposal = $this->propose($record, $kind);
        $this->assertModelExists($record);

        $this->approve($proposal)->assertRedirect(ProposalsScreen::getUrl())->assertSessionHas('status', __('The post was deleted.'));

        $this->assertModelMissing($record);
        $proposal->refresh();
        $this->assertSame([ProposalState::Approved, $this->admin->id, null, null], [$proposal->state, $proposal->decided_by, $proposal->explanation, $proposal->waiting_target]);
        $this->get('/admin/operations')->assertOk()->assertSee('Watcher');
    }

    public function test_an_approval_stops_the_login_and_leaves_the_posts(): void
    {
        $diary = $this->diary();
        $proposal = $this->propose($diary, memberId: $diary->member_id);
        $this->assertFalse($diary->member->fresh()->is_login_rejected);

        $this->approve($proposal)->assertSessionHas('status');

        $this->assertTrue($diary->member->fresh()->is_login_rejected);
        $this->assertModelExists($diary);
    }

    public function test_a_login_can_still_be_stopped_once_a_proposal_to_delete_its_post_is_approved(): void
    {
        $diary = $this->diary();
        $deletion = $this->propose($diary);
        $stop = $this->propose($diary, memberId: $diary->member_id, quote: 'Buy pills');
        $shown = $this->shown($stop);
        $this->approve($deletion)->assertSessionHas('status');
        $this->assertModelMissing($diary);

        // The page drawn before showed the post itself.
        $this->approve($stop, $shown)->assertSessionHas('error');
        $this->get('/admin/proposals')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('proposals.0.obstacle', null)
            ->where('proposals.0.posts.0', ['state' => 'deleted', 'quote' => 'Buy pills', 'post' => null]));
        $this->approve($stop)->assertSessionHas('status');
        $this->assertTrue($diary->member->fresh()->is_login_rejected);
    }

    public function test_a_post_deleted_otherwise_or_after_a_change_is_no_ground_to_stop_a_login(): void
    {
        $changed = $this->diary();
        $stop = $this->propose($changed, memberId: $changed->member_id, quote: 'Buy pills');
        $changed->update(['body' => 'Sorry, taken back']);
        $this->approve($this->propose($changed))->assertSessionHas('status');
        $this->approve($stop)->assertSessionHas('error');
        $this->assertFalse($changed->member->fresh()->is_login_rejected);

        $withdrawn = $this->diary();
        $this->propose($withdrawn);
        $stop = $this->propose($withdrawn, memberId: $withdrawn->member_id, quote: 'Buy pills');
        app(DeletePost::class)($withdrawn->member, $withdrawn);
        $this->approve($stop)->assertSessionHas('error');
        $this->assertFalse($withdrawn->member->fresh()->is_login_rejected);

        // Without a passage nothing is left to judge by.
        $silent = $this->diary();
        $stop = $this->propose($silent, memberId: $silent->member_id);
        $this->approve($this->propose($silent))->assertSessionHas('status');
        $this->approve($stop)->assertSessionHas('error');

        // An approval that died before it deleted anything, and then the author's own deletion.
        $undone = $this->diary();
        $this->propose($undone)->update(['state' => ProposalState::Approved, 'waiting_target' => null]);
        $stop = $this->propose($undone, memberId: $undone->member_id, quote: 'Buy pills');
        app(DeletePost::class)($undone->member, $undone);
        $this->approve($stop)->assertSessionHas('error');
        $this->assertFalse($undone->member->fresh()->is_login_rejected);
    }

    public function test_a_declined_proposal_changes_nothing_and_is_not_taken_again_while_the_post_stays_the_same(): void
    {
        $diary = $this->diary();
        $proposal = $this->propose($diary, quote: 'Buy pills');
        $this->post("/admin/proposals/{$proposal->id}/decline")->assertSessionHas('status');

        $this->assertModelExists($diary);
        $this->assertSame([ProposalState::Declined, null, null], [$proposal->refresh()->state, $proposal->explanation, $proposal->posts[0]['quote']]);
        $this->assertStringContainsString('declined', $this->refusal(fn () => $this->propose($diary)));
        $this->approve($proposal)->assertSessionHas('error');
        $this->assertModelExists($diary);

        $diary->update(['body' => 'Buy more pills now']);
        $this->assertSame(ProposalState::Waiting, $this->propose($diary)->state);
    }

    public function test_a_post_changed_after_the_proposal_can_no_longer_be_deleted_by_it(): void
    {
        $diary = $this->diary();
        $proposal = $this->propose($diary);
        $shown = $this->shown($proposal);
        $diary->update(['body' => 'Sorry, taken back']);

        // From a page drawn before the change, and from one drawn after it.
        $this->approve($proposal, $shown)->assertSessionHas('error');
        $this->approve($proposal)->assertSessionHas('error');
        $this->assertModelExists($diary);
        $this->assertSame(ProposalState::Waiting, $proposal->refresh()->state);

        $diary->delete();
        $this->approve($proposal)->assertSessionHas('error');
    }

    public function test_an_approval_holds_only_for_what_the_page_showed(): void
    {
        [$first, $second] = [$this->diary(), $this->diary(['body' => 'More pills'])];
        $second->update(['member_id' => $first->member_id]);
        $proposal = $this->propose([$first, $second], memberId: $first->member_id);
        $shown = $this->shown($proposal);
        $second->update(['body' => 'A nice day']);

        $this->approve($proposal, $shown)->assertSessionHas('error');
        $this->assertFalse($first->member->fresh()->is_login_rejected);
        // One of them still says what the AI read: shown so, it can be approved.
        $this->approve($proposal)->assertSessionHas('status');
        $this->assertTrue($first->member->fresh()->is_login_rejected);
    }

    public function test_an_approval_needs_a_recent_proof_of_identity(): void
    {
        $proposal = $this->propose($this->diary());
        $this->travel(16)->minutes();

        $this->approve($proposal)->assertRedirect(route('member.admin_entry', ['again' => 1]));
        $this->assertSame(ProposalState::Waiting, $proposal->refresh()->state);
    }

    public function test_a_member_and_a_guest_reach_none_of_it(): void
    {
        $proposal = $this->propose($this->diary());
        $this->signOutAdmin();
        $this->post("/admin/proposals/{$proposal->id}/approve", ['shown' => 'x'])->assertRedirect();
        $this->actingAs(Member::factory()->create(), 'member');
        $this->get('/admin/proposals')->assertForbidden();
        $this->post("/admin/proposals/{$proposal->id}/approve", ['shown' => $this->shown($proposal)]);
        $this->post("/admin/proposals/{$proposal->id}/decline");

        $this->assertSame(ProposalState::Waiting, $proposal->refresh()->state);
        $this->assertSame(1, Diary::query()->count());
    }

    public function test_two_administrators_at_once_carry_it_out_once(): void
    {
        $proposal = $this->propose($this->diary());
        $shown = $this->shown($proposal);
        $stale = $proposal->fresh();
        $approve = app(ApproveProposal::class);

        // The second press holds the row as it was before the first one, and the post as it was.
        AiProposal::query()->whereKey($proposal->id)->update(['state' => ProposalState::Declined, 'waiting_target' => null]);
        $this->assertSame(DecisionResult::NotWaiting, $approve($stale, $this->admin, $shown));
        $this->assertSame(1, Diary::query()->count());
    }

    public function test_a_timeline_post_stored_as_open_is_shown_as_one_for_all_members(): void
    {
        $post = TimelinePost::factory()->create(['visibility' => Visibility::Open]);

        $this->assertSame(Visibility::Members, ProposedPost::standing(PostKind::TimelinePost, $post->getKey())?->visibility());
    }

    public function test_a_post_that_goes_while_it_is_approved_is_not_said_to_be_deleted(): void
    {
        $diary = $this->diary();
        $proposal = $this->propose($diary);
        $this->mock(DeletePost::class)->shouldReceive('purge')->andReturnFalse();

        $this->approve($proposal)->assertSessionHas('error')->assertSessionMissing('status');
        $this->assertSame(ProposalState::Waiting, $proposal->refresh()->state);
        $this->assertDatabaseCount('admin_operations', 0);
    }

    public function test_an_operation_that_fails_leaves_the_proposal_waiting(): void
    {
        $post = TimelinePost::factory()->create(['visibility' => Visibility::Members]);
        $proposal = $this->propose($post, PostKind::TimelinePost);
        $this->mock(DeletePost::class)->shouldReceive('purge')->andThrow(new RuntimeException('disk'));

        $this->approve($proposal)->assertServerError();
        $this->assertSame([ProposalState::Waiting, $proposal->target], [$proposal->refresh()->state, $proposal->waiting_target]);
        $this->assertSame('It only sells things.', $proposal->explanation);
    }

    public function test_an_operation_that_fails_after_the_post_is_gone_leaves_nothing_to_approve(): void
    {
        $diary = $this->diary();
        $proposal = $this->propose($diary);
        $real = app(DeletePost::class);
        $this->mock(DeletePost::class)->shouldReceive('purge')->andReturnUsing(function (Diary $diary) use ($real): never {
            $real->purge($diary);
            throw new RuntimeException('disk');
        });

        $this->approve($proposal)->assertServerError();
        $this->assertModelMissing($diary);
        $this->assertSame(ProposalState::Approved, $proposal->refresh()->state);
    }

    public function test_one_proposed_again_while_an_operation_fails_waits_alone(): void
    {
        $diary = $this->diary();
        $this->mock(DeletePost::class)->shouldReceive('purge')->andReturnUsing(function () use ($diary): never {
            $this->propose($diary);
            throw new RuntimeException('disk');
        });

        $this->assertInstanceOf(RuntimeException::class, $this->approve($this->propose($diary))->exception);
        $this->assertSame([ProposalState::Waiting], AiProposal::query()->pluck('state')->all());
    }

    public function test_comments_written_since_the_page_was_drawn_are_not_deleted_unseen(): void
    {
        $diary = $this->diary();
        $proposal = $this->propose($diary);
        $shown = $this->shown($proposal);
        DiaryComment::factory()->create(['diary_id' => $diary->id]);

        $this->approve($proposal, $shown)->assertSessionHas('error');
        $this->assertModelExists($diary);
        $this->approve($proposal)->assertSessionHas('status');
        $this->assertModelMissing($diary);
    }

    public function test_a_declined_login_is_not_taken_again_with_some_of_the_posts_left_out(): void
    {
        $first = $this->diary();
        $second = $this->diary(['member_id' => $first->member_id]);
        $new = $this->diary(['member_id' => $first->member_id]);
        $this->post("/admin/proposals/{$this->propose([$first, $second], memberId: $first->member_id)->id}/decline")->assertSessionHas('status');

        $this->assertStringContainsString('declined this already', $this->refusal(fn () => $this->propose($second, memberId: $first->member_id)));
        $this->assertSame(ProposalState::Waiting, $this->propose([$second, $new], memberId: $first->member_id)->state);
    }

    public function test_a_topic_outlives_its_author_and_so_does_what_was_proposed_on_it(): void
    {
        $group = Group::factory()->create(['topic_read_access' => TopicReadAccess::Everyone]);
        $declined = GroupTopic::factory()->create(['group_id' => $group->id]);
        $waiting = GroupTopic::factory()->create(['group_id' => $group->id, 'member_id' => $declined->member_id]);
        $this->post("/admin/proposals/{$this->propose($declined, PostKind::Topic)->id}/decline");
        $proposal = $this->propose($waiting, PostKind::Topic);
        app(WithdrawMember::class)($declined->member);

        $this->assertStringContainsString('declined this already', $this->refusal(fn () => $this->propose($declined->fresh(), PostKind::Topic)));
        $this->approve($proposal)->assertSessionHas('status');
        $this->assertModelMissing($waiting);
    }

    public function test_the_history_forgets_the_name_of_an_ai_account_that_is_gone(): void
    {
        $this->approve($this->propose($this->diary()));
        $this->get('/admin/operations')->assertOk()->assertSee('Watcher');
        app(WithdrawMember::class)($this->ai);
        $this->get('/admin/operations')->assertOk()->assertDontSee('Watcher');
    }

    public function test_a_name_cannot_turn_the_sites_own_lines_around(): void
    {
        $diary = $this->diary();
        $diary->member->update(['name' => "\u{202E}Taro"]);
        $this->propose($diary, memberId: $diary->member_id);

        $this->get('/admin/proposals')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('proposals.0.title', __('Stop the login of :name', ['name' => 'Taro']))->where('proposals.0.member.name', 'Taro'));
    }

    public function test_what_a_proposal_needs(): void
    {
        $diary = $this->diary();
        $hidden = $this->diary(['visibility' => Visibility::Friends]);
        $other = $this->diary();
        $own = $this->diary(['member_id' => $this->admin->id]);
        $closed = GroupMessage::factory()->create(['group_id' => Group::factory()->create(['topic_read_access' => TopicReadAccess::MembersOnly])->id]);

        $this->assertStringContainsString('not one you may read', $this->refusal(fn () => $this->propose($hidden)));
        $this->assertStringContainsString('not one you may read', $this->refusal(fn () => $this->propose(DiaryComment::factory()->create(['diary_id' => $hidden->id]), PostKind::DiaryComment)));
        $this->assertStringContainsString('not one you may read', $this->refusal(fn () => $this->propose($closed, PostKind::TalkMessage)));
        GroupMember::factory()->create(['group_id' => $closed->group_id, 'member_id' => $this->ai->id]);
        $this->assertSame(ProposalState::Waiting, $this->propose($closed, PostKind::TalkMessage)->state);
        $this->assertStringContainsString('quote is not in', $this->refusal(fn () => $this->propose($diary, quote: 'I hate you')));
        $this->assertStringContainsString('has to be by the member', $this->refusal(fn () => $this->propose([$diary, $other], memberId: $diary->member_id)));
        $this->assertStringContainsString('cannot be stopped', $this->refusal(fn () => $this->propose($own, memberId: $this->admin->id)));

        $this->propose($diary);
        $this->assertStringContainsString('proposed already', $this->refusal(fn () => $this->propose($diary)));
        $this->assertDatabaseCount('ai_proposals', 2);
    }

    public function test_proposals_are_capped_at_once_and_in_a_day(): void
    {
        for ($i = 0; $i < MakeProposal::MAX_WAITING; $i++) {
            $this->propose($this->diary());
        }
        $this->assertStringContainsString('are waiting already', $this->refusal(fn () => $this->propose($this->diary())));

        AiProposal::query()->update(['state' => ProposalState::Declined, 'waiting_target' => null]);
        $row = AiProposal::query()->firstOrFail();
        for ($i = MakeProposal::MAX_WAITING; $i < MakeProposal::MAX_DAILY; $i++) {
            $row->replicate()->save();
        }
        $this->assertStringContainsString('in 24 hours', $this->refusal(fn () => $this->propose($this->diary())));
        $this->travel(25)->hours();
        $this->assertSame(ProposalState::Waiting, $this->propose($this->diary())->state);
    }

    public function test_one_nobody_answers_lapses_and_can_be_made_again(): void
    {
        $diary = $this->diary();
        $proposal = $this->propose($diary);
        $shown = $this->shown($proposal);
        $this->travel(AiProposal::DAYS)->days();
        $this->actingAsAdmin($this->admin);

        $this->approve($proposal, $shown)->assertSessionHas('error');
        $this->assertModelExists($diary);
        $this->assertSame(0, ProposalsScreen::badge());
        $this->assertNotSame($proposal->id, $this->propose($diary)->id);
    }

    public function test_the_screen_tells_the_post_from_what_the_ai_says_and_the_site_says_what_happens(): void
    {
        $diary = $this->diary();
        DiaryComment::factory()->count(2)->create(['diary_id' => $diary->id]);
        $this->propose($diary, quote: 'Buy pills');

        $this->get('/admin/proposals')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('proposals', false)
            ->where('proposals.0.title', __('Delete a post (:kind)', ['kind' => __('%Diary%')]))
            ->where('proposals.0.category', __('Spam or advertising'))
            ->where('proposals.0.explanation', 'It only sells things.')
            ->where('proposals.0.obstacle', null)
            ->where('proposals.0.posts.0.quote', 'Buy pills')
            ->where('proposals.0.posts.0.post.body', 'Buy pills now')
            ->where('proposals.0.posts.0.post.answers', 2));
    }

    public function test_a_diary_its_author_made_private_since_is_not_shown(): void
    {
        $diary = $this->diary();
        $this->propose($diary);
        $diary->update(['visibility' => Visibility::Private, 'body' => 'My secret']);

        $this->get('/admin/proposals')->assertOk()->assertDontSee('My secret')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('proposals.0.posts.0.post', null)->where('proposals.0.posts.0.state', 'changed')
            ->whereNot('proposals.0.obstacle', null));
    }

    public function test_declining_all_answers_only_those_the_page_showed(): void
    {
        $shown = [$this->propose($this->diary())->id, $this->propose($this->diary())->id];
        $since = $this->propose($this->diary());

        $this->post('/admin/proposals/decline', ['ids' => $shown])->assertSessionHas('status');
        $this->assertSame([$since->id], AiProposal::query()->waiting()->pluck('id')->all());
        $this->assertSame(3, Diary::query()->count());
    }

    public function test_the_screen_goes_with_the_last_account_once_nothing_waits(): void
    {
        $proposal = $this->propose($this->diary());
        app(LetPropose::class)($this->ai, $this->admin, ProposalLeave::Posts, false);
        $this->get('/admin/proposals')->assertOk();

        $this->post("/admin/proposals/{$proposal->id}/decline")->assertRedirect(url('/admin'));
        $this->get('/admin/proposals')->assertNotFound();
    }
}
