<?php

declare(strict_types=1);

namespace App\Admin\AiProposals;

use App\Admin\Members\MemberListScreen;
use App\Admin\Screen;
use App\Features\AdminOperations\AdminOperationSubject;
use App\Features\AdminOperations\AdminOperationText;
use App\Features\AiProposals\ProposableSetting;
use App\Features\AiProposals\ProposalAction;
use App\Features\AiProposals\ProposalLeave;
use App\Features\AiProposals\ProposalState;
use App\Features\AiProposals\ProposedPost;
use App\Features\AiProposals\Standing;
use App\Models\AiProposal;
use App\Models\Member;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * What an AI asks for, each beside what it is about as the site holds it now. Every sentence that says what would
 * happen is the site's; the AI's own words stand apart and marked (docs/internals/ai-proposals.md, "The screen").
 */
final class ProposalsScreen extends Screen
{
    private const int SHOWN = 20;

    private const int RECENT = 10;

    protected static int $navigationSort = 0;

    public static function slug(): string
    {
        return 'proposals';
    }

    public static function getNavigationLabel(): string
    {
        return __('Proposals by AI');
    }

    public static function getNavigationGroup(): string
    {
        return __('Content');
    }

    /** Not on a site that lets no AI account propose, once nothing is left to answer. */
    public static function canAccess(): bool
    {
        return self::proposers()->exists() || self::badge() > 0;
    }

    public static function badge(): int
    {
        return AiProposal::query()->waiting()->count();
    }

    public function links(): array
    {
        return [MemberListScreen::class];
    }

    /** @return array<string, mixed> */
    public function toProps(Member $actor): array
    {
        $waiting = AiProposal::query()->waiting()->with(['proposer.owner', 'member'])->orderBy('id')->limit(self::SHOWN)->get();

        return [
            ...$this->head(),
            'accounts' => self::proposers()->with('owner')->orderBy('id')->get()->map(self::account(...))->all(),
            'examples' => array_values(array_map(static fn (ProposalLeave $about): string => match ($about) {
                ProposalLeave::Posts => __('Look through the recent posts. If any is an advertisement or a nuisance, propose deleting it.'),
                ProposalLeave::Settings => __('Look over the settings of the site, and propose the changes you think are better.'),
            }, array_filter(ProposalLeave::cases(), static fn (ProposalLeave $about): bool => Member::query()->whereNotNull($about->value)->exists()))),
            'proposals' => $waiting->map(static fn (AiProposal $proposal): array => self::card($proposal, $actor))->all(),
            'more' => max(0, self::badge() - $waiting->count()),
            'recent' => AiProposal::query()->whereNot('state', ProposalState::Waiting)->with(['decider', 'member'])
                ->orderByDesc('decided_at')->orderByDesc('id')->limit(self::RECENT)->get()
                ->map(static fn (AiProposal $proposal): array => [
                    'id' => $proposal->id,
                    'title' => self::title($proposal),
                    'member' => in_array($proposal->action, [ProposalAction::StopLogin, ProposalAction::ChangeSetting], true) ? null : self::upright($proposal->member?->name),
                    'approved' => $proposal->state === ProposalState::Approved,
                    'by' => self::upright($proposal->decider?->name),
                    'at' => self::time($proposal->decided_at),
                    'change' => self::settled($proposal),
                ])->all(),
        ];
    }

    /** @return Builder<Member> */
    private static function proposers(): Builder
    {
        return Member::query()->where(static fn (Builder $any) => $any->whereNotNull(ProposalLeave::Posts->value)->orWhereNotNull(ProposalLeave::Settings->value));
    }

    /** @return array{name: string, url: string, owner: string|null, about: list<string>} */
    private static function account(Member $account): array
    {
        return [
            'name' => self::upright($account->name),
            'url' => MemberListScreen::urlFor($account),
            'owner' => $account->isAiAccount() ? self::upright(AdminOperationText::member($account->owner, (int) $account->owner_member_id)) : null,
            'about' => array_map(static fn (ProposalLeave $about): string => match ($about) {
                ProposalLeave::Posts => __('Posts and logins'),
                ProposalLeave::Settings => __('Settings'),
            }, array_values(array_filter(ProposalLeave::cases(), $account->mayPropose(...)))),
        ];
    }

    /** @return array<string, mixed> */
    private static function card(AiProposal $proposal, Member $actor): array
    {
        $standing = Standing::of($proposal, $actor);
        $member = $proposal->member;

        return [
            'id' => $proposal->id,
            'action' => $proposal->action->value,
            'title' => self::title($proposal),
            'proposer' => $proposal->proposer === null ? null : self::account($proposal->proposer),
            'proposedAt' => self::time($proposal->created_at),
            'expiresAt' => self::time($proposal->expires_at),
            'member' => $member === null ? null : [
                'id' => (int) $member->getKey(),
                'name' => self::upright($member->name),
                'url' => MemberListScreen::urlFor($member),
                'registeredAt' => self::time($member->created_at),
                'lastLoginAt' => self::time($member->last_login_at),
                'isAi' => $member->isAiAccount(),
            ],
            'posts' => array_map(static fn (array $named): array => [
                'state' => $named['state'],
                'quote' => $named['quote'],
                'post' => $named['post'] === null ? null : self::post($named['post']),
            ], $standing->posts),
            'change' => $standing->change === null ? null : self::change($standing->change),
            'category' => $proposal->action === ProposalAction::ChangeSetting ? null : $proposal->category->label(),
            'explanation' => $proposal->explanation,
            'obstacle' => $standing->obstacle,
            'shown' => $standing->digest(),
        ];
    }

    /**
     * @param  array{setting: ProposableSetting, now: string, after: string}  $change
     * @return array<string, mixed>
     */
    private static function change(array $change): array
    {
        ['setting' => $setting, 'now' => $now, 'after' => $after] = $change;
        $side = static fn (string $read): array => ['value' => $setting->wording($read), 'meaning' => $setting->meaning($read)];

        return [
            'screen' => ['label' => $setting->screen::getNavigationLabel(), 'url' => $setting->screen::getUrl()],
            'help' => $setting->help(),
            'isText' => $setting->isText(),
            'now' => $side($now),
            'after' => $side($after),
        ];
    }

    /**
     * What an answered proposal would have changed, so that an administrator can put the value back.
     *
     * @return array{isText: bool, before: string, after: string}|null
     */
    private static function settled(AiProposal $proposal): ?array
    {
        $setting = $proposal->setting === null ? null : ProposableSetting::find($proposal->setting['key']);

        return $setting === null ? null : [
            'isText' => $setting->isText(),
            'before' => $setting->wording($setting->read($proposal->setting['before'])),
            'after' => $setting->wording($setting->read($proposal->setting['after'])),
        ];
    }

    /** @return array<string, mixed> */
    private static function post(ProposedPost $post): array
    {
        $parent = $post->parent();
        $visibility = $post->visibility();

        return [
            'kind' => AdminOperationSubject::of($post->record)?->label(),
            'on' => $parent === null ? null : [
                'kind' => AdminOperationSubject::of($parent->record)?->label(),
                'text' => Str::limit(Str::squish((string) self::upright(($reading = $parent->reading())['title'] ?? $reading['body'])), 60, '…'),
            ],
            'group' => self::upright($post->group()?->name),
            'visibility' => $visibility === null ? null : __($visibility->label()),
            'answers' => $post->answers(),
            'postedAt' => self::time($post->record->getAttribute('created_at')),
            ...$post->reading(),
        ];
    }

    private static function title(AiProposal $proposal): string
    {
        if ($proposal->action === ProposalAction::StopLogin) {
            return __('Stop the login of :name', ['name' => self::upright($proposal->member?->name) ?? __('%Withdrawn_member%')]);
        }

        if ($proposal->action === ProposalAction::ChangeSetting) {
            $setting = ProposableSetting::find($proposal->setting['key']);

            return $setting === null ? __('Change a setting') : __('Change a setting (:setting)', ['setting' => $setting->label()]);
        }

        return __('Delete a post (:kind)', ['kind' => match ($proposal->posts[0]['type'] ?? null) {
            'diary' => __('%Diary%'),
            'diary-comment' => __('%Diary% Comment'),
            'timeline-post' => __('%Activity% post'),
            'talk-message' => __('Talk message'),
            'topic' => __('%Topic%'),
            'topic-comment' => __('%Topic% comment'),
            'event' => __('Event'),
            'event-comment' => __('Event comment'),
            default => '?',
        }]);
    }

    /** A member's text inside the site's own line, without the characters that would turn the rest of the line around. */
    private static function upright(?string $text): ?string
    {
        return $text === null ? null : preg_replace('/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
    }

    private static function time(?CarbonInterface $at): ?string
    {
        return $at?->format('Y-m-d H:i');
    }
}
