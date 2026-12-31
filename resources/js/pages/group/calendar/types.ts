import type { IdentityColor } from '@/components/sections/identity-visual';
import type { MemberRef, OwnPart } from '../../community/types';

/** App\Features\GroupCalendar\Repeat: the first day says which weekday, or which day of the month. */
export type Repeat = 'week' | 'two_weeks' | 'month_day' | 'month_weekday' | 'year';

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
    /** The days above are then those of its first time. */
    repeats: Repeat | null;
    until: string | null;
    /** App\Support\IdentityColor; null is that of its place. */
    color: IdentityColor | null;
}

/** Where an entry is kept: a group's calendar, or null for the member's own, which nobody else sees. */
export type Place = number | null;

/** Characters, as App\Features\GroupCalendar\CalendarEntryInput has them. */
export const ENTRY_LIMITS = { title: 200, place: 200, note: 2000 } as const;

export const calendarPath = (place: Place): string => (place === null ? '/calendar' : `/groups/${place}/calendar`);

export interface Entry extends EntryDraft {
    id: number;
    groupId: Place;
    /** Those it begins on, of the days shown. */
    days: string[];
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
    part: OwnPart | null;
}

export interface CalendarGroup {
    id: number;
    name: string;
    color: IdentityColor | null;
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
    groupId: Place;
    title: string;
    start: string;
    end: string;
    time: string | null;
    endTime: string | null;
    place: string | null;
    /** As CSS takes it. */
    color: string;
    /** null for an event, which has a page of its own. */
    entry: Entry | null;
    eventId: number | null;
    /** What the viewer has in the event; null for an entry, which has no roster. */
    part: OwnPart | null;
}
