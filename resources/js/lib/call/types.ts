import type { LiveTicket } from '@/lib/live';

export interface CallMember {
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
}

/** `person` is one browser in one call: joining again makes a new one. */
export interface CallPerson {
    person: number;
    member: CallMember;
}

export interface CallPace {
    connecting: number;
    alone: number;
    connected: number;
}

export interface JoinedCall {
    person: number;
    people: CallPerson[];
    servers: RTCIceServer[];
    pace: CallPace;
    live: LiveTicket | null;
}

export interface HeardCall {
    people: CallPerson[];
    signals: { id: number; from: number; body: string }[];
    live?: LiveTicket | null;
}

/** What two browsers tell each other through the server until they hear each other. */
export type Signal =
    | { type: 'offer'; round: number; sdp: string }
    | { type: 'answer'; round: number; sdp: string }
    /** Addresses found after the offer or the answer had left. */
    | { type: 'candidates'; round: number; candidates: RTCIceCandidateInit[] };
