<?php

declare(strict_types=1);

namespace App\Features\Polls\Serializers;

use App\Features\Member\Serializers\MemberRefSerializer;
use App\Features\Polls\PollHost;
use App\Features\Polls\Queries\PollReader;
use App\Models\Member;
use App\Models\Poll;
use App\Models\PollOption;
use Illuminate\Database\Eloquent\Model;

/** The one shape both surfaces draw. The names travel only where the poll shows them, and never to a guest. */
final class PollSerializer
{
    /**
     * @param  bool  $away  drawn through a link, so it says where it comes from
     * @return array<string, mixed>
     */
    public static function poll(Poll $poll, ?Member $viewer, bool $away = false): array
    {
        $tally = app(PollReader::class)->tally($poll, $viewer);
        $host = $poll->pollable;
        $canVote = PollHost::canVote($poll, $viewer);

        return [
            'id' => (int) $poll->getKey(),
            'question' => $poll->question,
            // A post written with no words of its own has the question for its body.
            'isAsked' => ! $away && $host->getAttribute('body') === $poll->question,
            'multiple' => $poll->is_multiple,
            'showsNames' => $poll->shows_names,
            'closesAt' => $poll->closes_at?->toIso8601String(),
            'ended' => $poll->hasEnded(),
            'voters' => $tally->voters,
            'options' => $poll->options->map(static fn (PollOption $option): array => [
                'id' => (int) $option->getKey(),
                'label' => $option->label,
                'count' => $tally->counts[$option->getKey()] ?? 0,
                'mine' => in_array((int) $option->getKey(), $tally->mine, true),
                'faces' => array_map(MemberRefSerializer::ref(...), $tally->faces[$option->getKey()] ?? []),
            ])->values()->all(),
            'canVote' => $canVote,
            // Why a reader who sees it cannot choose.
            'needs' => $canVote ? null : ($viewer === null ? 'signIn' : 'join'),
            'canManage' => PollHost::canManage($poll, $viewer),
            'url' => route('polls.show', $poll),
            'source' => $away ? [
                'author' => PollHost::author($poll)?->name,
                'place' => PollHost::place($host),
                // By way of the poll's own address, which counts the comments to find the page.
                'url' => route('polls.show', $poll),
            ] : null,
        ];
    }

    /** @return array<string, mixed>|null */
    public static function of(Model $post, ?Member $viewer): ?array
    {
        $poll = app(PollReader::class)->of($post, $viewer);

        return $poll === null || $poll->pollable === null ? null : self::poll($poll, $viewer);
    }
}
