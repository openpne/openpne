import type { MemberRef } from '@/pages/community/types';
import type { ReactionEffect } from './effects';

/** What is drawn in place of an emoji: a picture where imageUrl is set, else the name on its color. */
export interface ReactionFace {
    name: string;
    color: string | null;
    textColor: string | null;
    imageUrl: string | null;
}

/**
 * One reaction the site offers. `emoji` is what the endpoints are sent: the emoji itself, or an
 * opaque token for a word or a picture, which carries its face.
 */
export interface ReactionOption {
    emoji: string;
    effect: ReactionEffect;
    face?: ReactionFace;
}

export interface ReactionChip {
    emoji: string;
    count: number;
    mine: boolean;
    /** Absent for an emoji, and for a chip this page drew ahead of the server's answer. */
    face?: ReactionFace;
}

/** Who holds one emoji on a piece of content: the exact count, and at most Reactors::PER_EMOJI names. */
export interface ReactorGroup {
    emoji: string;
    count: number;
    face?: ReactionFace;
    members: MemberRef[];
}
