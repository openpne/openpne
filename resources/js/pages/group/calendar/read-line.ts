import { addDays, addMonths, nthOf, realDay, weekday } from './days.ts';
import type { Repeat } from './types.ts';

export interface Reading {
    /** null where the line names no day. */
    start: string | null;
    end: string | null;
    time: string | null;
    endTime: string | null;
    /** The end time is of the day after: 22:00-6:00. */
    overnight: boolean;
    /** Every week, every month: `start` is then the first of them. */
    repeats: Repeat | null;
    /** What is left of the line, as it was typed. */
    title: string;
}

const WEEK = '日月火水木金土';
/** From `today` to a weekday of the week `ahead` weeks on; a week said in words begins on Monday. */
const inWeek = (today: string, day: number, ahead: number): string => addDays(today, ((day + 6) % 7) - ((weekday(today) + 6) % 7) + ahead * 7);
const nextOne = (today: string, day: number): string => addDays(today, (day - weekday(today) + 7) % 7);

/** Full-width digits and marks as plain ones, unit for unit, so that a place in it is the same place in the line. */
export const plain = (line: string): string =>
    Array.from({ length: line.length }, (_, at) => {
        const unit = line.charAt(at);
        const folded = unit.normalize('NFKC');

        return /[～~]/.test(unit) ? '〜' : /[‐‑–—−]/.test(unit) ? '-' : folded.length === 1 ? folded : unit;
    }).join('');

/** Whole, so that 水曜日 is not taken for 水曜 where what follows it forbids the match. */
const WEEKDAY = '([日月火水木金土])曜(?:日(?!本)|(?!日))';
/** Not another day after it, as in 毎週月水金, nor a word that makes it a day beside this one. */
const ALONE = '(?!\\s*(?:[・、,と&〜/か-]|から)?\\s*(?:第|\\d{1,2}\\s*[日月/]|[日月火水木金土](?:曜|[・、,\\s]|$)))(?!\\s*の?\\s*(?:前|翌|次|おき|以外|除))';
/** A day still named once the repeat is taken out: a start, an end or a second day of it, which nothing here can hold. */
const DAY_LEFT = /\d\s*(?:月|\/)\s*\d|\d\s*日(?!間|目)|[日月火水木金土]曜/;
/** The first day from `today` on, within some months, that `of` finds in a month. */
function firstFrom(today: string, of: (year: number, month: number) => string | null): string | null {
    for (let n = 0; n < 13; n++) {
        const [year, month] = addMonths(today.slice(0, 7), n).split('-').map(Number) as [number, number];
        const day = of(year, month);
        if (day !== null && day >= today) {
            return day;
        }
    }

    return null;
}
const nthWeekday = (year: number, month: number, nth: number, on: number): string | null =>
    Array.from({ length: 31 }, (_, at) => realDay(year, month, at + 1)).find((day) => day !== null && weekday(day) === on && nthOf(day) === nth) ?? null;

/** 1/20, 1月20日(水), 2027年1月20日; the 日 of 1/20 日直 is of the title */
const DATE = '(?:(\\d{4})\\s*[年/]\\s*)?(?<!\\d)(\\d{1,2})\\s*(?:月|/)\\s*(\\d{1,2})(?!\\d|[月万千百]|\\s+[万千百]|(?<=月\\s*\\d{1,2})\\s+月)(?:(?<=月\\s*\\d{1,2})\\s*日|日|\\s+日(?=\\s|$))?';
const NAMED = '(?:\\s*の?\\s*[(]?[日月火水木金土](?:曜日?|(?=[)]))[)]?)?';
/** 19:00, 19時, 夜7時半 */
const HALF = '(午前|午後|早朝|朝|深夜|夜中|夜|夕方|夕|お昼|昼)?の?\\s*';
const HOUR = '\\s*時(?!間)\\s*(?:(半)|(\\d{1,2})\\s*分)?';
const CLOCK = `${HALF}(?<!\\d)(\\d{1,2})(?::(\\d{2})(?!\\d)|${HOUR})`;
/** 7pm, 7:30 pm */
const CLOCK_12 = '(?<![\\d:])(\\d{1,2})(?::(\\d{2}))?\\s*([ap])\\.?m\\b\\.?';
const TO = '\\s*(?:〜|-|to|から)\\s*';
/** Before a time that stands alone: in 1〜3時 the 3 is the end of something, and reading it as the start would be wrong. */
const NOT_AN_END = '(?<!\\d\\s*(?:〜|-)\\s*)';

function clock(half: string | undefined, h: string, m: string | undefined): string | null {
    let hour = Number(h);
    const minute = m === undefined ? 0 : m === '半' ? 30 : Number(m);
    // 夜12時 and 深夜1時 are of the next day to one writer and of this day to another.
    if (half === '深夜' || half === '夜中' || (/夜|夕/.test(half ?? '') && (hour < 3 || hour === 12)) || (half === '午前' && hour === 12)) {
        return null;
    }
    if ((/午後|夜|夕/.test(half ?? '') && hour < 12) || (/昼/.test(half ?? '') && hour < 6)) {
        hour += 12;
    }

    return hour < 24 && minute < 60 ? `${String(hour).padStart(2, '0')}:${String(minute).padStart(2, '0')}` : null;
}

const clock12 = (h: string, m: string | undefined, half: string): string | null =>
    Number(h) >= 1 && Number(h) <= 12 ? clock(undefined, String((Number(h) % 12) + (half.toLowerCase() === 'p' ? 12 : 0)), m) : null;

/**
 * Reads the day, the time and the rest out of one line; `today` is the site's day. Days are read in Japanese
 * and in digits, times in English too. A guess is only ever shown for the writer to see before it is sent.
 */
export function readLine(line: string, today: string): Reading {
    let text = plain(line);
    let left = line;
    const take = (pattern: RegExp, accept: (found: RegExpExecArray) => boolean): boolean => {
        const found = pattern.exec(text);
        if (found === null || !accept(found)) {
            return false;
        }
        const after = found.index + found[0].length;
        // 明日の練習, but not 明日 のり弁
        const rest = text.charAt(after) === 'の' ? after + 1 : after;
        const cut = (from: string) => `${from.slice(0, found.index)} ${from.slice(rest)}`;
        [text, left] = [cut(text), cut(left)];

        return true;
    };

    let time: string | null = null;
    let endTime: string | null = null;
    let overnight = false;
    /** An end before its start is of the next day from the afternoon on. From the morning on, 10時〜2時, it is more likely meant for the afternoon. */
    const between = (from: string | null, to: string | null): boolean => {
        if (from === null || to === null || from === to || (to < from && (from < '12:00' || to > '12:00'))) {
            return false;
        }
        [time, endTime, overnight] = [from, to, to < from];

        return true;
    };
    // The times first: the digits of "10:30-11:30" would be read as a day.
    const timed =
        take(new RegExp(`${CLOCK_12}${TO}${CLOCK_12}`, 'i'), (m) => between(clock12(m[1]!, m[2], m[3]!), clock12(m[4]!, m[5], m[6]!))) ||
        // 7-9pm, and 10-2pm from the morning.
        take(new RegExp(`(?<![\\d:/])(\\d{1,2})(?::(\\d{2}))?${TO}${CLOCK_12}`, 'i'), (m) => {
            const to = clock12(m[3]!, m[4], m[5]!);
            const from = clock12(m[1]!, m[2], m[5]!);

            return between(from !== null && to !== null && from < to ? from : clock12(m[1]!, m[2], 'a'), to);
        }) ||
        take(new RegExp(`${NOT_AN_END}${CLOCK_12}`, 'i'), (m) => (time = clock12(m[1]!, m[2], m[3]!)) !== null) ||
        // 午後1時〜3時 ends in the afternoon as well.
        take(new RegExp(`${CLOCK}${TO}${CLOCK}(?:\\s*まで)?`), (m) =>
            between(clock(m[1], m[2]!, m[3] ?? m[4] ?? m[5]), clock(m[6] ?? (Number(m[7]) < 12 ? m[1] : undefined), m[7]!, m[8] ?? m[9] ?? m[10])),
        ) ||
        take(new RegExp(`${HALF}(?<![\\d:/月])(\\d{1,2})${TO}(\\d{1,2})${HOUR}(?:\\s*まで)?`), (m) =>
            between(clock(m[1], m[2]!, undefined), clock(Number(m[3]) < 12 ? m[1] : undefined, m[3]!, m[4] ?? m[5])),
        ) ||
        take(new RegExp(`${NOT_AN_END}${CLOCK}(?:\\s*(?:〜(?!\\s*\\d)|から)|[にの](?=\\s))?`), (m) => (time = clock(m[1], m[2]!, m[3] ?? m[4] ?? m[5])) !== null);
    if (!timed) {
        time = endTime = null;
    }

    let start: string | null = null;
    let end: string | null = null;
    const dated = (y: string | undefined, m: string, d: string): string | null => {
        const year = y === undefined ? Number(today.slice(0, 4)) : Number(y);
        const day = realDay(year, Number(m), Number(d));

        // One long gone by means next year's; one just gone by is taken as written.
        return day !== null && y === undefined && day < addDays(today, -60) ? realDay(year + 1, Number(m), Number(d)) : day;
    };
    let repeats: Repeat | null = null;
    const again = (rhythm: Repeat, first: string | null): boolean => {
        if (first === null) {
            return false;
        }
        [repeats, start] = [rhythm, first];

        return true;
    };
    if (/毎[日週月年]|隔週|おき/.test(text)) {
        // What is not one of these is left as written: one day read out of it would pass for all.
        const whole = [text, left] as const;
        const found =
            take(new RegExp(`(毎週|隔週)\\s*の?\\s*${WEEKDAY}${ALONE}`), (m) => again(m[1] === '毎週' ? 'week' : 'two_weeks', nextOne(today, WEEK.indexOf(m[2]!)))) ||
            take(new RegExp(`毎月\\s*の?\\s*第\\s*([1-4])\\s*${WEEKDAY}${ALONE}`), (m) =>
                again('month_weekday', firstFrom(today, (y, month) => nthWeekday(y, month, Number(m[1]), WEEK.indexOf(m[2]!)))),
            ) ||
            take(new RegExp(`毎月\\s*の?\\s*(\\d{1,2})\\s*日(?!間|目)${ALONE}`), (m) => again('month_day', firstFrom(today, (y, month) => realDay(y, month, Number(m[1]))))) ||
            take(new RegExp(`毎年\\s*の?\\s*(\\d{1,2})\\s*(?:月|/)\\s*(\\d{1,2})(?!\\d)(?:\\s*日|(?!\\s*日))${ALONE}`), (m) => again('year', firstFrom(today, (y, month) => (month === Number(m[1]) ? realDay(y, month, Number(m[2])) : null))));
        if (found && DAY_LEFT.test(text)) {
            [text, left] = whole;
            repeats = start = null;
        }
    } else {
        void (
            // 1/2から3日間
            take(new RegExp(`${DATE}${NAMED}\\s*(?:〜|から|の)?\\s*(\\d{1,2})\\s*日間`), (m) => {
                start = dated(m[1], m[2]!, m[3]!);
                end = start === null || Number(m[4]) === 0 ? null : addDays(start, Number(m[4]) - 1);

                return end !== null;
            }) ||
            take(new RegExp(`${DATE}${NAMED}\\s*(?:〜|-|から)\\s*(?:(\\d{1,2})\\s*(?:月|/)\\s*)?(\\d{1,2})(?![\\d:時])(?!\\s*(?:日間|週|泊|[かヶケカ]月|人|名|回))\\s*日?${NAMED}(?:\\s*まで)?`), (m) => {
                const first = dated(m[1], m[2]!, m[3]!);
                if (first === null) {
                    return false;
                }
                const year = Number(first.slice(0, 4));
                let last = realDay(year, Number(m[4] ?? m[2]), Number(m[5]));
                if (last !== null && last < first && m[4] !== undefined) {
                    last = realDay(year + 1, Number(m[4]), Number(m[5]));
                }
                if (last === null || last < first) {
                    return false;
                }
                [start, end] = [first, last];

                return true;
            }) ||
            take(new RegExp(`${DATE}${NAMED}`), (m) => (start = dated(m[1], m[2]!, m[3]!)) !== null) ||
            take(/(再来週|来週|今週)\s*の?\s*([日月火水木金土])曜日?/, (m) => {
                start = inWeek(today, WEEK.indexOf(m[2]!), { 今週: 0, 来週: 1, 再来週: 2 }[m[1]!]!);

                return true;
            }) ||
            take(/(今日|明日(?![香菜奈])|あした|明後日|あさって)/, (m) => {
                start = addDays(today, { 今日: 0, 明日: 1, あした: 1, 明後日: 2, あさって: 2 }[m[1]!]!);

                return true;
            }) ||
            take(/(?<!\d)(\d{1,2})\s*(日|週間)後/, (m) => {
                start = addDays(today, Number(m[1]) * (m[2] === '日' ? 1 : 7));

                return true;
            }) ||
            take(/([日月火水木金土])曜日?/, (m) => {
                start = nextOne(today, WEEK.indexOf(m[1]!));

                return true;
            }) ||
            take(/(?<![\d月/])(\d{1,2})日(?!間|目)/, (m) => {
                const [y, month] = today.split('-').map(Number) as [number, number];
                const here = realDay(y, month, Number(m[1]));
                start = here !== null && here >= today ? here : realDay(month === 12 ? y + 1 : y, (month % 12) + 1, Number(m[1]));

                return start !== null;
            })
        );
    }

    const title = left.replace(/^\s*(?:から|[、,，にのは])(?=\s|$)/, '').replace(/^\s*[、,，]/, '').replace(/ {2,}/g, ' ').trim();

    return { start, end, time, endTime, overnight, repeats, title };
}
