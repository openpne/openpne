import type { GridImage } from '@/components/image-grid';
import type { MemberRef } from '@/pages/community/types';

export interface YearComment {
    id: number;
    day: string;
    body: string;
    author: MemberRef | null;
    byOrganizer: boolean;
}

export interface EventYear {
    id: number;
    name: string;
    openDate: string;
    openTime: string | null;
    area: string;
    body: string;
    announced: string;
    deadline: string | null;
    organizer: MemberRef | null;
    headcount: number;
    people: MemberRef[];
    pictures: GridImage[];
    before: YearComment[];
    after: YearComment[];
    talked: boolean;
}

/** What the years have in common: 「第8回 川べりの花見 2026」 is 「川べりの花見」. A name that is nothing but its number stays. */
export function occasionOf(name: string): string {
    return (
        name
            .replace(/^第?\s*[\d０-９]+\s*回\s*/, '')
            .replace(/\s*[（(]?[\d０-９]{4}\s*年?度?[）)]?\s*$/, '')
            .replace(/^[\d０-９]{4}\s*年?度?の?\s*/, '')
            .trim() || name
    );
}

const at = (day: string) => Date.parse(`${day}T00:00:00Z`);

/** Days from the first to the second; negative when the second comes earlier. */
export const daysTo = (from: string, to: string): number => Math.round((at(to) - at(from)) / 86_400_000);

export const plusDays = (day: string, days: number): string => new Date(at(day) + days * 86_400_000).toISOString().slice(0, 10);

/** The day of the next time when nobody has set it: 52 weeks on, so that it falls on the same weekday. */
export function nextYear(day: string, today: string): string {
    let next = plusDays(day, 364);
    while (next < today) {
        next = plusDays(next, 364);
    }

    return next;
}

export type Step = { offset: number; key: string } & (
    | { kind: 'announced' | 'deadline' | 'day' }
    | { kind: 'said'; comment: YearComment }
);

/**
 * What an organizer did, in the order of the days: the call for people, what they wrote on the way, the deadline, the day itself,
 * and what everyone said of it afterwards.
 */
export function stepsOf(year: EventYear): Step[] {
    const offset = (day: string) => daysTo(year.openDate, day);

    return [
        { kind: 'announced' as const, key: 'announced', offset: offset(year.announced) },
        ...year.before.filter(({ byOrganizer }) => byOrganizer).map((comment) => ({ kind: 'said' as const, key: `c${comment.id}`, offset: offset(comment.day), comment })),
        ...(year.deadline === null ? [] : [{ kind: 'deadline' as const, key: 'deadline', offset: offset(year.deadline) }]),
        { kind: 'day' as const, key: 'day', offset: 0 },
        ...year.after.map((comment) => ({ kind: 'said' as const, key: `c${comment.id}`, offset: offset(comment.day), comment })),
    ].sort((a, b) => a.offset - b.offset || rank(a) - rank(b));
}

/** On one day: the call comes before what is said, and the day itself before what is said of it. */
const rank = (step: Step): number => (step.kind === 'said' ? 1 : step.kind === 'deadline' ? 2 : 0);
