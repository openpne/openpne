import type { MemberRef } from '../../community/types';

/** What a form of an entry holds. Days are `Y-m-d`, times `H:i`, as written on the site's clock. */
export interface EntryDraft {
    title: string;
    start: string;
    end: string;
    /** null is a whole day. */
    time: string | null;
    endTime: string | null;
    place: string | null;
    note: string | null;
}

export interface Entry extends EntryDraft {
    id: number;
    groupId: number;
    /** null once they have withdrawn. */
    author: MemberRef | null;
    editor: MemberRef | null;
}

export interface CalendarEvent {
    id: number;
    groupId: number;
    title: string;
    start: string;
    time: string | null;
    place: string | null;
}

export interface CalendarGroup {
    id: number;
    name: string;
    canWrite: boolean;
}

export interface CalendarWindow {
    /** A Sunday, and a Saturday some weeks later. */
    from: string;
    to: string;
    /** `Y-m`, or null for the weeks from this one on. */
    month: string | null;
    /** What a link to one entry asked for. */
    day: string | null;
}

/** An entry or an event, as the table and the lists draw both. */
export interface Item {
    key: string;
    groupId: number;
    title: string;
    start: string;
    end: string;
    time: string | null;
    endTime: string | null;
    place: string | null;
    /** null for an event, which has a page of its own. */
    entry: Entry | null;
    eventId: number | null;
}
