<?php

namespace App\Features\Member\Actions;

use App\Auth\Reauth\ReauthGrants;
use App\Auth\Reauth\ReauthPurpose;
use App\Auth\SessionCredential;
use App\Auth\SessionRevocation;
use App\Features\AdminOperations\Actions\RecordAdminOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Features\AiAccount\AiAccountTokens;
use App\Features\AiAccount\MemberTokens;
use App\Features\Diary\Actions\DeleteDiary;
use App\Features\Diary\DiaryThreadLock;
use App\Features\Group\Actions\DeleteGroup;
use App\Features\Group\GroupRole;
use App\Features\GroupEvent\EventWaitingList;
use App\Features\GroupTodo\Actions\ReleaseTodos;
use App\Features\Member\Events\MemberWithdrawn;
use App\Features\Polls\PollSweep;
use App\Features\Timeline\Actions\DeleteTimelinePost;
use App\Features\Timeline\TimelineThreadLock;
use App\Models\Diary;
use App\Models\DiaryComment;
use App\Models\File;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Member;
use App\Models\Reaction;
use App\Models\TimelinePost;
use App\Support\SecurityLog;
use App\Support\ViewerRelations;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use RuntimeException;

/**
 * There is deliberately no wrapping transaction: the purges below destroy image bytes irreversibly,
 * so they must not sit inside anything that can roll back. The caller authorizes; nothing here
 * checks the actor.
 */
class WithdrawMember
{
    public function __construct(
        private readonly DeleteDiary $deleteDiary,
        private readonly DeleteTimelinePost $deleteTimelinePost,
        private readonly DeleteGroup $deleteGroup,
        private readonly EventWaitingList $waiting,
    ) {}

    /** @param  Member|null  $actor  the administrator withdrawing the member from the admin panel; null for the member themselves */
    public function __invoke(Member $member, ?Member $actor = null): void
    {
        $this->start($member);
        $this->purge($member, $actor);
    }

    /**
     * Committed before the first purge, so an administrator loses no content, and kept if the
     * withdrawal stops part-way, so GrantAdministrator refuses the half-purged member. The same commit
     * signs every device out and ends every token, the member's and their AI accounts'. A member
     * withdrawing themselves passes their session and grant, claimed in the same commit and only for
     * a withdrawal not yet started, and every refusal leaves the grant unused.
     *
     * @throws AdministratorRoleHeld
     * @throws WithdrawalStarted
     */
    public function start(Member $member, ?Session $session = null, mixed $grant = null): void
    {
        // Defensive: the admin UI hides the action for id 1, so reaching here is a programming error.
        if ((int) $member->getKey() === 1) {
            throw new RuntimeException('The primary member cannot be withdrawn.');
        }

        DB::transaction(function () use ($member, $session, $grant): void {
            $locked = Member::whereKey($member->getKey())->lockForUpdate()->first();
            // Ahead of the credential, which a start committed since this request passed the door has ended.
            if ($session !== null && $locked?->withdrawal_started_at !== null) {
                throw new WithdrawalStarted;
            }
            if ($session !== null && ($locked === null || ! SessionCredential::stillHolds($session, $locked))) {
                throw new AuthenticationException;
            }
            if ($locked === null) {
                return; // already gone; purge() finds nothing
            }

            if ($locked->isAdministrator()) {
                throw new AdministratorRoleHeld;
            }

            if ($session !== null) {
                ReauthGrants::claim($session, $locked, ReauthPurpose::Withdrawal, null, $grant);
            }

            if ($locked->withdrawal_started_at === null) {
                $locked->forceFill(['withdrawal_started_at' => now()])->save();
            }

            SessionRevocation::revokeWithdrawing($locked);
            MemberTokens::deleteAll($locked);
            AiAccountTokens::revokeOwnedBy($locked);
        }, attempts: 3);
    }

    /** Once start() committed, also to finish a withdrawal that stopped part-way. */
    public function purge(Member $member, ?Member $actor = null): void
    {
        // Read before the row is gone: the event, dispatched after the delete, carries only these scalars.
        $memberId = (int) $member->getKey();
        $name = (string) $member->name;
        $email = (string) $member->email;
        $locale = $member->locale ?? (string) config('app.locale');
        $wasAiAccount = $member->isAiAccount();

        // Before anything else: `owner_member_id` is RESTRICT, so this row cannot go while an owned
        // account survives.
        $this->drainAiAccounts($member, $actor);

        $this->drainGroups($member);

        // purge(), not the cascade: the cascade drops the `*_image` link rows but never the File bytes.
        foreach ($member->diaries()->get() as $diary) {
            $this->deleteDiary->purge($diary);
        }

        // Top-level only: an image lives only on a top-level post, and a reply cascades with its
        // parent or with the member row.
        $topLevelPosts = TimelinePost::query()
            ->where('member_id', $member->getKey())
            ->whereNull('in_reply_to_id')
            ->get();

        foreach ($topLevelPosts as $post) {
            ($this->deleteTimelinePost)($post);
        }

        $left = [];
        $deleted = $this->deleteMemberRow($member, $actor, $left);

        ViewerRelations::flush();

        // Of two withdrawals under way at once, the member's own and an administrator's, the one that deleted the row reports it.
        if (! $deleted) {
            return;
        }

        // `sessions.user_id` carries no foreign key; the start left every device's row, and a sign-in since adds one.
        rescue(fn () => SessionRevocation::purgeDeletedMemberSessions($memberId));

        // Before the dispatch: enqueueing listeners is fallible and must not suppress the audit records.
        if ($actor !== null) {
            app(RecordAdminOperation::class)(AdminOperationType::MemberWithdrawn, $actor, $memberId);
        }
        SecurityLog::event('member.withdrawn', [
            'member_id' => $memberId,
            'actor' => $actor === null ? 'self' : 'admin',
            'admin_member_id' => $actor?->getKey(),
        ]);

        foreach ($left as $eventId) {
            $this->waiting->fill($eventId);
        }

        MemberWithdrawn::dispatch($memberId, $name, $email, $locale, $wasAiAccount);
    }

    /**
     * The dissolve runs after each group's lock commits, so its byte purge stays outside that
     * transaction. Re-runnable: deleteMemberRow() calls it again if a membership raced in, or if a group
     * found to have no one else was joined before its dissolve and has to be handed over.
     */
    private function drainGroups(Member $member): void
    {
        foreach ($this->handOverAdminGroups($member) as $group) {
            $this->deleteGroup->purgeUnlessJoined($group, $member);
        }
    }

    /**
     * The recursion ends at depth one because CreateAiAccount refuses an AI account an AI account of
     * its own, so there is no depth guard. Not routed through DeleteAiAccount, which logs the owner's
     * deliberate retirement of one account.
     */
    private function drainAiAccounts(Member $member, ?Member $actor): void
    {
        foreach ($member->aiAccounts()->get() as $aiAccount) {
            $this($aiAccount, $actor);
        }
    }

    /**
     * The delete waits until the member holds no membership and owns no AI account. A membership
     * would otherwise be FK-cascaded away silently and strand a group admin-less, while an AI account
     * would abort the delete on its RESTRICT foreign key.
     *
     * @param  list<int>  $left  set to the events that a place came free in
     * @return bool false when another withdrawal had already deleted the row
     */
    private function deleteMemberRow(Member $member, ?Member $actor, array &$left): bool
    {
        $id = $member->getKey();

        // A request already past the door when the start signed it out, or a sign-in since, can re-join; the cap
        // bounds that spin and throws with the content purged and the row kept.
        for ($attempt = 0; $attempt < 10; $attempt++) {
            // Retried on deadlock: the member's own diary comment or reply from another device holds that content row and waits on this member row.
            $swept = [];
            $deleted = DB::transaction(function () use ($id, &$swept, &$left): ?bool {
                // While this row is X-locked a concurrent `group_members` insert blocks on InnoDB's
                // FK parent-row lock until we commit, after which it fails the FK.
                $locked = Member::whereKey($id)->lockForUpdate()->first();
                if ($locked === null) {
                    return false; // already gone
                }

                $hasMembership = GroupMember::query()
                    ->where('member_id', $id)
                    ->lockForUpdate()
                    ->exists();
                if ($hasMembership) {
                    return null; // raced in before the lock — drain again below
                }

                // The same re-read for the other restrict: CreateAiAccount takes this very row's
                // lock first, so an account created after the drain is either already visible here
                // or blocked until this transaction commits — after which its FK has no parent.
                if ($locked->aiAccounts()->lockForUpdate()->exists()) {
                    return null;
                }

                $left = EventWaitingList::leftBy((int) $id);
                $swept = $this->sweepTimeline($id) + $this->sweepDiaries($id);

                // Keyed by the address, which the next member may register with.
                Password::broker(config('fortify.passwords'))->deleteToken($locked);
                $locked->delete(); // MemberObserver purges the member's files after this commit

                return true;
            }, attempts: 3);

            if ($deleted !== null) {
                rescue(fn () => $this->deleteFilesOf($swept));

                return $deleted;
            }

            $this->drainAiAccounts($member, $actor);
            $this->drainGroups($member);
        }

        throw new RuntimeException("Member {$id} still held memberships or AI accounts after the withdrawal drain cap.");
    }

    /**
     * Re-enumerated under the member row's lock, not from the earlier drain: a post committed from
     * another device in between goes with the member row's cascade, which reaches neither a reaction
     * nor a File. The thread is re-read under its lock with a locking read: a consistent read would show the
     * transaction's snapshot, taken before the thread was held (docs/internals/timeline.md, "Reactions").
     *
     * @return array<string, list<int>> morph class => ids of the posts whose Files the caller deletes after the commit
     */
    private function sweepTimeline(int $memberId): array
    {
        $roots = [];
        $rows = TimelinePost::query()
            ->where('member_id', $memberId)
            ->orderByRaw('coalesce(in_reply_to_id, id)')
            ->orderBy('id')
            ->get(['id', 'in_reply_to_id']);

        foreach ($rows as $row) {
            // The member's own root exclusively, as the cascade will take it; another member's root
            // shared, so an in-flight reply holding it through its foreign key is not waited on.
            if (! TimelineThreadLock::hold($row, shared: $row->in_reply_to_id !== null)) {
                continue;
            }

            $ids = $row->in_reply_to_id === null
                ? [(int) $row->getKey(), ...$row->replies()->sharedLock()->pluck('id')->all()] // locking: the snapshot predates the hold
                : [(int) $row->getKey()];

            Reaction::query()
                ->where('reactable_type', $row->getMorphClass())
                ->whereIntegerInRaw('reactable_id', $ids)
                ->delete();
            PollSweep::of($row->getMorphClass(), $ids);

            // An image lives only on a top-level post.
            if ($row->in_reply_to_id === null) {
                $roots[] = (int) $row->getKey();
            }
        }

        return [(new TimelinePost)->getMorphClass() => $roots];
    }

    /**
     * The diaries too: a comment the member left on another's diary stays with a null author, so its
     * reactions stay with it.
     *
     * @return array<string, list<int>> as sweepTimeline()
     */
    private function sweepDiaries(int $memberId): array
    {
        $diaryIds = [];
        $allCommentIds = [];
        $diaries = Diary::query()->where('member_id', $memberId)->orderBy('id')->get(['id']);

        foreach ($diaries as $diary) {
            if (! DiaryThreadLock::hold($diary)) {
                continue;
            }

            $commentIds = $diary->comments()->sharedLock()->pluck('id')->all(); // locking: the snapshot predates the hold

            Reaction::query()
                ->where('reactable_type', $diary->getMorphClass())
                ->where('reactable_id', $diary->getKey())
                ->delete();
            Reaction::query()
                ->where('reactable_type', (new DiaryComment)->getMorphClass())
                ->whereIntegerInRaw('reactable_id', $commentIds)
                ->delete();
            PollSweep::of($diary->getMorphClass(), [(int) $diary->getKey()]);
            PollSweep::of((new DiaryComment)->getMorphClass(), $commentIds);

            $diaryIds[] = (int) $diary->getKey();
            array_push($allCommentIds, ...$commentIds);
        }

        return [(new Diary)->getMorphClass() => $diaryIds, (new DiaryComment)->getMorphClass() => $allCommentIds];
    }

    /**
     * After the commit, since the bytes are irreversible, and by owner, since the image rows are gone: reading
     * those inside the transaction would need locks that hold up other members' posts.
     *
     * @param  array<string, list<int>>  $owners
     */
    private function deleteFilesOf(array $owners): void
    {
        foreach ($owners as $type => $ids) {
            foreach (array_chunk($ids, 500) as $chunk) {
                File::query()
                    ->where('related_entity_type', $type)
                    ->whereIntegerInRaw('related_entity_id', $chunk)
                    ->lazyById(100)
                    ->each(fn (File $file) => rescue(fn () => $file->delete()));
            }
        }
    }

    /**
     * Each membership is removed under the group row's lock and the departing role is re-read there,
     * never from the enumeration snapshot (docs/internals/group-boards.md, "The group row is the
     * lock"). Every membership is enumerated, not only the admin ones, so each delete is serialized
     * under that lock.
     *
     * @return array<int, Group>
     */
    private function handOverAdminGroups(Member $member): array
    {
        $memberships = GroupMember::query()
            ->where('member_id', $member->getKey())
            ->get();

        $toDissolve = [];

        foreach ($memberships as $membership) {
            $group = DB::transaction(function () use ($membership, $member): ?Group {
                $group = Group::whereKey($membership->group_id)->lockForUpdate()->first();
                if ($group === null) {
                    return null; // already dissolved by a concurrent withdrawal
                }

                // Re-read the seat under the lock; a concurrent path may already have removed it.
                $locked = GroupMember::query()
                    ->where('group_id', $group->getKey())
                    ->where('member_id', $member->getKey())
                    ->first();
                if ($locked === null) {
                    return null;
                }

                // The seat goes with the group: were it removed here, a withdrawal that stops before the dissolve
                // would leave the group with no member, and finishing the withdrawal would no longer find it.
                if ($locked->role === GroupRole::Admin && ! GroupMember::query()
                    ->where('group_id', $group->getKey())
                    ->where('member_id', '!=', $member->getKey())
                    ->exists()) {
                    return $group;
                }

                $locked->delete();
                app(ReleaseTodos::class)($group, [(int) $member->getKey()]);

                // A transfer nominating the leaving member dies with the seat, and a leaving admin's note goes with them (docs/internals/group-boards.md, "The group row is the lock").
                if ((int) $group->pending_admin_member_id === (int) $member->getKey()) {
                    $group->pending_admin_member_id = null;
                    $group->pending_admin_note = null;
                    $group->save();
                } elseif ($locked->role === GroupRole::Admin && $group->pending_admin_note !== null) {
                    $group->pending_admin_note = null;
                    $group->save();
                }

                if ($locked->role !== GroupRole::Admin) {
                    return null;
                }

                $hasOtherAdmin = GroupMember::query()
                    ->where('group_id', $group->getKey())
                    ->where('role', GroupRole::Admin->value)
                    ->exists();

                if ($hasOtherAdmin) {
                    return null;
                }

                $successor = GroupMember::query()
                    ->where('group_id', $group->getKey())
                    // A person before an AI account, which nobody can sign in to and hand the group over from.
                    ->orderBy(Member::query()->selectRaw('owner_member_id is not null')->whereColumn('members.id', 'group_members.member_id'))
                    ->orderBy('id') // longest-tenured remaining member
                    ->firstOrFail();

                $successor->update(['role' => GroupRole::Admin]);

                // The departed admin's nomination does not bind the successor (docs/internals/group-boards.md, "The group row is the lock").
                $group->pending_admin_member_id = null;
                $group->pending_admin_note = null;
                $group->save();

                return null;
            });

            if ($group !== null) {
                $toDissolve[] = $group;
            }
        }

        return $toDissolve;
    }
}
