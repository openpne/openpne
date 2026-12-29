<?php

declare(strict_types=1);

namespace App\Features\AiProposals\Actions;

use App\Admin\Members\MemberOperation;
use App\Features\AiProposals\ProposableSetting;
use App\Features\AiProposals\ProposalAction;
use App\Features\AiProposals\ProposalCategory;
use App\Features\AiProposals\ProposalRefused;
use App\Features\AiProposals\ProposalState;
use App\Features\AiProposals\ProposedPost;
use App\Mcp\PostKind;
use App\Models\AiProposal;
use App\Models\Member;
use App\Support\SecurityLog;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Writes the proposal and touches nothing else. Every refusal is told, since the caller is an AI that can act on it. */
class MakeProposal
{
    /** Waiting at once, for one AI account: more than that nobody reads one by one. */
    public const MAX_WAITING = 20;

    /** In 24 hours, answered or not. */
    public const MAX_DAILY = 50;

    public const MAX_POSTS = 5;

    public const MAX_EXPLANATION = 300;

    public const MAX_QUOTE = 200;

    /**
     * @param  Member  $proposer  the AI account
     * @param  non-empty-list<array{type: PostKind, id: int, quote: string|null}>  $posts
     * @param  int|null  $memberId  whose login to stop; not read for a post
     *
     * @throws ProposalRefused
     */
    public function __invoke(Member $proposer, ProposalAction $action, array $posts, ?int $memberId, ProposalCategory $category, string $explanation): AiProposal
    {
        $read = array_map(static fn (array $named): ProposedPost => self::check($proposer, $named), $posts);
        if ($action === ProposalAction::StopLogin) {
            foreach ($read as $post) {
                if ((int) $post->record->getAttribute('member_id') !== $memberId) {
                    throw new ProposalRefused('Every post named has to be by the member whose login you propose to stop.');
                }
            }
            $member = Member::query()->find($memberId);
            if ($member === null || ! MemberOperation::RejectLogin->isOfferedOn($member, $proposer)) {
                throw new ProposalRefused('The login of this member cannot be stopped, or is stopped already.');
            }
            $target = $action->value.':'.$memberId;
        } else {
            $memberId = ($id = $read[0]->record->getAttribute('member_id')) === null ? null : (int) $id;
            $target = $action->value.':'.$read[0]->kind->value.':'.$read[0]->record->getKey();
        }

        $rows = array_map(static fn (ProposedPost $post, array $named): array => ['type' => $named['type']->value, 'id' => $named['id'], 'version' => $post->version(), 'quote' => $named['quote']], $read, $posts);

        return self::keep($proposer, $action, $target, static fn (): bool => self::declined($target, $rows), [
            'member_id' => $memberId,
            'posts' => $rows,
            'category' => $category,
            'explanation' => $explanation,
        ]);
    }

    /**
     * @param  string  $value  in the form the tools give and take (ProposableSetting::read())
     *
     * @throws ProposalRefused
     */
    public function forSetting(Member $proposer, string $name, string $value, string $explanation): AiProposal
    {
        $setting = ProposableSetting::withinReach($name)
            ?? throw new ProposalRefused("No such setting, or not one an AI may read or propose to change: {$name}. list-settings has those you may.");
        $before = $setting->current();
        $after = $setting->accept($value);
        if ($setting->read($after) === $setting->read($before)) {
            throw new ProposalRefused('The setting has this value already.');
        }
        if (mb_strlen($setting->read($before)) > ProposableSetting::MAX_TEXT) {
            throw new ProposalRefused('The text in place is longer than '.ProposableSetting::MAX_TEXT.' characters, too long to compare. Tell the person you work for what to change in it.');
        }
        $change = ['key' => $setting->key->value, 'before' => $before, 'after' => $after];
        $target = ProposalAction::ChangeSetting->value.':'.$change['key'];
        // One made for a value that is no longer in place can only be cleared away, and must not keep this one out.
        AiProposal::query()->whereKey(AiProposal::query()->where('waiting_target', $target)->get(['id', 'setting'])
            ->filter(static fn (AiProposal $stale): bool => $stale->setting['before'] !== $before)->modelKeys())->delete();

        return self::keep($proposer, ProposalAction::ChangeSetting, $target, static fn (): bool => AiProposal::query()->where('target', $target)->where('state', ProposalState::Declined)
            ->get(['id', 'setting'])->contains(static fn (AiProposal $declined): bool => $declined->setting['before'] === $before && $declined->setting['after'] === $after), [
                'posts' => [],
                'setting' => $change,
                'category' => ProposalCategory::Other,
                'explanation' => $explanation,
            ]);
    }

    /**
     * @param  Closure(): bool  $declined  whether an administrator has said no to the same before
     * @param  array<string, mixed>  $about
     *
     * @throws ProposalRefused
     */
    private static function keep(Member $proposer, ProposalAction $action, string $target, Closure $declined, array $about): AiProposal
    {
        try {
            $proposal = DB::transaction(static function () use ($proposer, $action, $target, $declined, $about): AiProposal {
                // The proposer's row orders the calls of one account, so that two at once are both counted.
                Member::whereKey($proposer->getKey())->lockForUpdate()->firstOrFail();
                // Read first and deleted by key: a deletion that finds nothing would lock the gap others insert into.
                AiProposal::query()->whereKey(AiProposal::query()->where('waiting_target', $target)->where('expires_at', '<=', now())->pluck('id'))->delete();

                $own = AiProposal::query()->where('proposer_id', $proposer->getKey());
                if ((clone $own)->waiting()->count() >= self::MAX_WAITING) {
                    throw new ProposalRefused(self::MAX_WAITING.' proposals are waiting already. Stop proposing until an administrator has answered some, and tell them so.');
                }
                if ((clone $own)->where('created_at', '>', now()->subDay())->count() >= self::MAX_DAILY) {
                    throw new ProposalRefused('No more than '.self::MAX_DAILY.' proposals are taken in 24 hours. Tell the administrator what is left.');
                }
                if ($declined()) {
                    throw new ProposalRefused('An administrator has declined this already, and nothing has changed since. Do not propose it again.');
                }

                return AiProposal::create([
                    'proposer_id' => $proposer->getKey(),
                    'action' => $action,
                    ...$about,
                    'state' => ProposalState::Waiting,
                    'target' => $target,
                    'waiting_target' => $target,
                    'expires_at' => now()->addDays(AiProposal::DAYS),
                ]);
            }, attempts: 5);
        } catch (UniqueConstraintViolationException) {
            throw new ProposalRefused('This is proposed already and waits for an administrator.');
        }

        SecurityLog::event('ai_proposal.proposed', [
            'proposal_id' => $proposal->id, 'proposer_id' => $proposal->proposer_id,
            'action' => $action->value, 'target' => $target,
        ]);

        return $proposal;
    }

    /**
     * Whether every post named has been declined for this target as it is now, in one proposal or over several: leaving
     * some out makes no new case.
     *
     * @param  non-empty-list<array{type: string, id: int, version: string, quote: string|null}>  $rows
     */
    private static function declined(string $target, array $rows): bool
    {
        $key = static fn (array $row): string => $row['type'].':'.$row['id'].':'.$row['version'];
        $seen = AiProposal::query()->where('target', $target)->where('state', ProposalState::Declined)->get(['id', 'posts'])
            ->flatMap(static fn (AiProposal $proposal): array => array_map($key, $proposal->posts))->all();

        return array_diff(array_map($key, $rows), $seen) === [];
    }

    /** @param  array{type: PostKind, id: int, quote: string|null}  $named */
    private static function check(Member $proposer, array $named): ProposedPost
    {
        $post = ProposedPost::readableBy($proposer, $named['type'], $named['id'])
            ?? throw new ProposalRefused("No such post, or not one you may read: {$named['type']->value} {$named['id']}.");
        if ($named['quote'] !== null && ! $post->holds($named['quote'])) {
            throw new ProposalRefused("The quote is not in {$named['type']->value} {$named['id']}. Copy it from the post, character for character, or leave it out.");
        }

        return $post;
    }
}
