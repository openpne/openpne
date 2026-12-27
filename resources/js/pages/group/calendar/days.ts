import { IDENTITY_COLORS } from '../../../components/sections/identity-visual.ts';
import type { CalendarEvent, Entry, Item } from './types.ts';

/** Of an entry that is no group's: none of those a group can have. */
export const OWN_COLOR = '#78716c';

const utc = (day: string): Date => new Date(`${day}T00:00:00Z`);
const iso = (date: Date): string => date.toISOString().slice(0, 10);

export const addDays = (day: string, n: number): string => iso(new Date(utc(day).getTime() + n * 86_400_000));
export const weekday = (day: string): number => utc(day).getUTCDay();
export const daysBetween = (from: string, to: string): number => Math.round((utc(to).getTime() - utc(from).getTime()) / 86_400_000);

export function addMonths(month: string, n: number): string {
    const [y, m] = month.split('-').map(Number) as [number, number];

    return iso(new Date(Date.UTC(y, m - 1 + n, 1))).slice(0, 7);
}

/** The day as `Y-m-d`, or null where the month has no such day. */
export function realDay(year: number, month: number, day: number): string | null {
    const date = new Date(Date.UTC(year, month - 1, day));

    return date.getUTCMonth() === month - 1 && date.getUTCDate() === day ? iso(date) : null;
}

/** Which of its weekday in its month a day is; from the 29th on it is the last. */
export const nthOf = (day: string): 1 | 2 | 3 | 4 | 'last' => {
    const n = Math.ceil(Number(day.slice(8)) / 7);

    return n === 5 ? 'last' : (n as 1 | 2 | 3 | 4);
};

export function weeksBetween(from: string, to: string): string[][] {
    return Array.from({ length: Math.floor(daysBetween(from, to) / 7) + 1 }, (_, week) => Array.from({ length: 7 }, (__, n) => addDays(from, week * 7 + n)));
}

/** `groupColor` is what an entry with none of its own, and every event, is drawn in. In the order of a day: what lasts all of it first, then by the clock. */
export function itemsOf(entries: Entry[], events: CalendarEvent[], groupColor: (groupId: number) => string): Item[] {
    return [
        ...entries.flatMap((entry) => entry.days.map((day): Item => ({ key: `entry-${entry.id}-${day}`, groupId: entry.groupId, title: entry.title, start: day, end: addDays(day, daysBetween(entry.start, entry.end)), time: entry.time, endTime: entry.endTime, place: entry.place, color: entry.color !== null ? IDENTITY_COLORS[entry.color] : entry.groupId === null ? OWN_COLOR : groupColor(entry.groupId), entry, eventId: null, part: null }))),
        ...events.map((event): Item => ({ key: `event-${event.id}`, groupId: event.groupId, title: event.title, start: event.start, end: event.start, time: event.time, endTime: null, place: event.place, color: groupColor(event.groupId), entry: null, eventId: event.id, part: event.part })),
    ].sort((a, b) => a.start.localeCompare(b.start) || (a.time ?? '').localeCompare(b.time ?? '') || a.key.localeCompare(b.key, 'en', { numeric: true }));
}

const MOST = 3;
const SOON_DAYS = 14;

/** The next few of `items`, and of those that come once, or once a year, the next few soon: what comes back every week is known, and would leave no place for them. */
export function comingUp(items: Item[], today: string): Item[] {
    const next = items.slice(0, MOST);
    const rare = items.filter((item) => item.start >= today && item.start <= addDays(today, SOON_DAYS) && [undefined, null, 'year'].includes(item.entry?.repeats)).slice(0, MOST);

    return items.filter((item) => next.includes(item) || rare.includes(item));
}

export const onDay = (items: Item[], day: string): Item[] => items.filter((item) => item.start <= day && item.end >= day);

/** The lines of a week, each holding for every day what stands there: a run of several days keeps one line. */
export function lanes(week: string[], items: Item[]): (Item | null)[][] {
    const rows: (Item | null)[][] = [];
    const here = items.filter((item) => item.start <= week[6]! && item.end >= week[0]!);
    // The runs first, so that they are what stays when a day holds more than is drawn.
    for (const item of [...here.filter((one) => one.start !== one.end), ...here.filter((one) => one.start === one.end)]) {
        const covered = week.map((day) => day >= item.start && day <= item.end);
        let row = rows.find((line) => covered.every((yes, at) => !yes || line[at] === null));
        if (row === undefined) {
            row = week.map(() => null);
            rows.push(row);
        }
        for (const [at, yes] of covered.entries()) {
            if (yes) {
                row[at] = item;
            }
        }
    }

    return rows;
}
