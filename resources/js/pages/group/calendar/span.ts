import { addDays, daysBetween } from './days.ts';

/** Days and times as the form holds them: '' where none is written. */
export interface Span {
    start: string;
    time: string;
    end: string;
    endTime: string;
}

const HOUR = 3_600_000;
const at = (day: string, time: string): number => new Date(`${day}T${time}:00Z`).getTime();
const endAt = (instant: number): Pick<Span, 'end' | 'endTime'> => {
    const written = new Date(instant).toISOString();

    return { end: written.slice(0, 10), endTime: written.slice(11, 16) };
};

/** Typed at a keyboard, a year is 0002 before it is 2027. */
export const isWritten = (day: string): boolean => /^[1-9]\d{3}-/.test(day);

/** The end goes along with the start, so that it lasts as long as before. One that is not after the start has no length to keep. */
export function moveStart(from: Span, to: Pick<Span, 'start' | 'time'>): Span {
    if (!isWritten(from.end)) {
        return { ...from, ...to };
    }
    const timed = from.time !== '' && from.endTime !== '' && to.time !== '';
    const days = daysBetween(from.start, from.end);
    const lasts = timed ? at(from.end, from.endTime) - at(from.start, from.time) : days;
    if (timed ? lasts <= 0 : lasts < 0) {
        return { ...from, ...to, end: from.end < to.start ? to.start : from.end };
    }

    return timed ? { ...to, ...endAt(at(to.start, to.time) + lasts) } : { ...from, ...to, end: addDays(to.start, days) };
}

/** An hour from the next full one on, whatever the day; of several days it is the last that ends then. */
export function withTimes(span: Span, hourNow: number): Span {
    const time = `${String(Math.min(hourNow + 1, 23)).padStart(2, '0')}:00`;

    return { ...span, time, ...endAt(at(span.end, time) + HOUR) };
}

/** Whether the last day is there only for the night: without the end time it would be a day more. */
export const isOvernight = ({ start, time, end, endTime }: Span): boolean => isWritten(start) && isWritten(end) && time !== '' && endTime !== '' && endTime <= time && daysBetween(start, end) === 1;

/** The days alone. What ends at midnight, or before a day is over, does not last into the day that begins then. */
export function wholeDays(span: Span): Span {
    const { start, end, endTime } = span;
    const lastsInto = !isOvernight(span) && !(endTime === '00:00' && isWritten(end) && end > start);

    return { start, time: '', end: lastsInto ? end : addDays(end, -1), endTime: '' };
}
