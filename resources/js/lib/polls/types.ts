import type { MemberRef } from '@/pages/community/types';

/** App\Features\Polls\Serializers\PollSerializer::poll(). */
export interface PollData {
    id: number;
    question: string;
    /** The post's body is the question already. */
    isAsked: boolean;
    multiple: boolean;
    showsNames: boolean;
    closesAt: string | null;
    ended: boolean;
    /** People, not votes: one who chose twice counts once. */
    voters: number;
    options: PollChoice[];
    canVote: boolean;
    /** What a reader who cannot vote has to do first. */
    needs: 'signIn' | 'join' | null;
    canManage: boolean;
    url: string;
    /** Where it was made, when this is its link; null on the post it was made in. */
    source: { author: string | null; place: string; url: string } | null;
}

export interface PollChoice {
    id: number;
    label: string;
    count: number;
    mine: boolean;
    /** The last to choose it; empty where names are not shown. */
    faces: MemberRef[];
}

/** What a post carries of polls, beside its link card. */
export interface CarriesPolls {
    poll: PollData | null;
    /** The poll its first link leads to. */
    linkedPoll: PollData | null;
}

/** A poll being written, in the names the server validates. A type and not an interface, which an Inertia form would refuse. */
export type PollDraft = {
    question: string;
    options: string[];
    multiple: boolean;
    names: boolean;
    /** The site's own clock, `Y-m-dTH:i`, as every instant on it is read; null for no deadline. */
    closes_at: string | null;
};

/** App\Features\Polls\PollDraft. */
export const POLL_LIMITS = { question: 100, label: 60, minOptions: 2, maxOptions: 10 } as const;
