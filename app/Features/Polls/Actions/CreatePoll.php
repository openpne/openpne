<?php

declare(strict_types=1);

namespace App\Features\Polls\Actions;

use App\Features\Polls\PollDraft;
use App\Models\Poll;
use Illuminate\Database\Eloquent\Model;

/** Called by the action that writes the post, inside its transaction and, for an edited one, under its row's lock. */
final class CreatePoll
{
    /** A post that already has a poll keeps it: a second edit form was open. */
    public static function in(Model $host, ?PollDraft $draft): void
    {
        $at = ['pollable_type' => $host->getMorphClass(), 'pollable_id' => $host->getKey()];

        if ($draft === null) {
            return;
        }
        // The edited post may be gone by now, and its poll would be left without one.
        if (! $host->wasRecentlyCreated && ($host->newQuery()->toBase()->where('id', $host->getKey())->lockForUpdate()->value('id') === null || Poll::query()->where($at)->exists())) {
            return;
        }

        $poll = Poll::create([
            ...$at,
            'question' => $draft->question,
            'is_multiple' => $draft->multiple,
            'shows_names' => $draft->showsNames,
            'closes_at' => $draft->closesAt,
        ]);
        $poll->options()->createMany(array_map(
            static fn (string $label, int $index): array => ['label' => $label, 'number' => $index + 1],
            $draft->options,
            array_keys($draft->options),
        ));
    }
}
