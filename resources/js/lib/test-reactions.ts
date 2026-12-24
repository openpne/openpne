import type { ReactionOption } from './reactions/types.ts';

/** A vocabulary of plain emoji, as `ReactionVocabulary::offered()` ships it. */
export function offering(...emoji: string[]): ReactionOption[] {
    return emoji.map((each) => ({ emoji: each, effect: 'none' }));
}
