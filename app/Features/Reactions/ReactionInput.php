<?php

declare(strict_types=1);

namespace App\Features\Reactions;

use Illuminate\Validation\Rule;

/** What a reaction takes. Asked after each surface's own gate, so a refused request cannot tell an invalid payload from a valid one. */
final class ReactionInput
{
    /**
     * What may be added is the site's vocabulary and nothing else: the picker offers exactly this
     * set, so anything else is a client that made it up.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return ['emoji' => ['required', 'string', Rule::in(ReactionVocabulary::all())]];
    }

    /**
     * Bounded by the column, not the vocabulary, so an emoji the site withdrew can still be removed.
     *
     * @return array<string, list<string>>
     */
    public static function removeRules(): array
    {
        return ['emoji' => ['required', 'string', 'max:32']];
    }
}
