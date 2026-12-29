<?php

declare(strict_types=1);

namespace App\Features\AiProposals;

use App\Admin\Content\PostReading;
use App\Admin\Members\MemberOperation;
use App\Features\AdminOperations\AdminOperationType;
use App\Mcp\PostKind;
use App\Models\AdminOperation;
use App\Models\AiProposal;
use App\Models\Member;

/** What a proposal is about, read from the site at this moment; asked for the screen and again as the administrator approves. */
final readonly class Standing
{
    /**
     * @param  list<array{post: ProposedPost|null, state: 'same'|'changed'|'deleted'|'gone', quote: string|null}>  $posts
     * @param  int  $lost  what others wrote that a deletion takes with it
     * @param  array{setting: ProposableSetting, now: string, after: string}|null  $change  the values in the form of ProposableSetting::read()
     */
    private function __construct(public array $posts, public ?string $obstacle, private int $lost, public ?array $change = null) {}

    public static function of(AiProposal $proposal, Member $actor): self
    {
        if ($proposal->action === ProposalAction::ChangeSetting) {
            return self::ofSetting($proposal);
        }

        $posts = array_map(static function (array $named): array {
            $kind = PostKind::tryFrom($named['type']);
            $post = $kind === null ? null : ProposedPost::standing($kind, $named['id']);
            // What only its author sees now is not shown to an administrator either.
            $hidden = $post !== null && ! PostReading::allows($post->record);

            return [
                'post' => $hidden ? null : $post,
                'state' => match (true) {
                    $post === null => self::deletedAsNamed($named) ? 'deleted' : 'gone',
                    $hidden || ! hash_equals($named['version'], $post->version()) => 'changed',
                    default => 'same',
                },
                'quote' => $named['quote'],
            ];
        }, $proposal->posts);
        $states = array_column($posts, 'state');

        return new self($posts, match (true) {
            $proposal->action === ProposalAction::DeletePost => match ($states[0]) {
                'gone', 'deleted' => __('The post is already gone.'),
                'changed' => __('The post was changed after the proposal, so this proposal cannot be approved. To delete the post as it is now, use the list of posts.'),
                default => null,
            },
            $proposal->member === null || ! MemberOperation::RejectLogin->isOfferedOn($proposal->member, $actor) => __('The login of this member cannot be stopped, or is stopped already.'),
            array_intersect(['same', 'deleted'], $states) === [] => __('None of the posts it is based on is left as it was then, so this proposal cannot be approved. To stop the login all the same, use the member list.'),
            default => null,
        }, $proposal->action === ProposalAction::DeletePost ? $posts[0]['post']?->answers() ?? 0 : 0);
    }

    private static function ofSetting(AiProposal $proposal): self
    {
        ['key' => $key, 'before' => $before, 'after' => $after] = $proposal->setting;
        $setting = ProposableSetting::find($key);
        if ($setting === null) {
            return new self([], __('This setting is no longer on this site.'), 0);
        }
        $now = $setting->current();
        $change = ['setting' => $setting, 'now' => $setting->read($now), 'after' => $setting->read($after)];

        return new self([], match (true) {
            $setting->holdsHtml() => __('The notice is written as HTML now, so this proposal cannot be approved. To change it, use its own screen.'),
            $change['now'] === $change['after'] => __('The setting has this value already.'),
            $now !== $before => __('The setting was changed after the proposal, so this proposal cannot be approved. To change it as it is now, use its own screen.'),
            ! $setting->takes($change['after']) => __('The setting no longer takes this value.'),
            default => null,
        }, 0, $change);
    }

    /**
     * Whether an administrator deleted the post by approving a proposal about it as it is named here. It then still speaks
     * against its author, by the passage quoted, which was found in it; without one there is nothing left to judge by. The
     * operation history says that the approval did delete it: the state is written before, and stays when nothing was.
     *
     * @param  array{type: string, id: int, version: string, quote: string|null}  $named
     */
    private static function deletedAsNamed(array $named): bool
    {
        if ($named['quote'] === null) {
            return false;
        }
        $approved = AiProposal::query()->where('target', ProposalAction::DeletePost->value.':'.$named['type'].':'.$named['id'])
            ->where('state', ProposalState::Approved)->get(['id', 'posts'])
            ->filter(static fn (AiProposal $approved): bool => $approved->posts[0]['version'] === $named['version'])->modelKeys();

        return $approved !== [] && AdminOperation::query()->where('operation', AdminOperationType::ContentDeleted)->where('subject_id', $named['id'])->get(['id', 'details'])
            ->contains(static fn (AdminOperation $deletion): bool => in_array($deletion->details['proposal'] ?? null, $approved, true));
    }

    /** Sent back with the approval, which then holds only for what the page showed. */
    public function digest(): string
    {
        return hash('sha256', (string) json_encode([
            array_map(static fn (array $named): array => [$named['state'], $named['post']?->version()], $this->posts),
            $this->obstacle === null,
            $this->lost,
            $this->change === null ? null : [$this->change['now'], $this->change['after']],
        ]));
    }
}
