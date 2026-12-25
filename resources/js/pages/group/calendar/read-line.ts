import { addDays, realDay, weekday } from './days.ts';

export interface Reading {
    /** null where the line names no day. */
    start: string | null;
    end: string | null;
    time: string | null;
    endTime: string | null;
    /** What is left of the line, as it was typed. */
    title: string;
}

const WEEK = '日月火水木金土';
/** From `today` to a weekday of the week `ahead` weeks on; a week said in words begins on Monday. */
const inWeek = (today: string, day: number, ahead: number): string => addDays(today, ((day + 6) % 7) - ((weekday(today) + 6) % 7) + ahead * 7);
const nextOne = (today: string, day: number): string => addDays(today, (day - weekday(today) + 7) % 7);

/** Full-width digits and marks as plain ones, unit for unit, so that a place in it is the same place in the line. */
const plain = (line: string): string =>
    Array.from({ length: line.length }, (_, at) => {
        const unit = line.charAt(at);
        const folded = unit.normalize('NFKC');

        return /[～~]/.test(unit) ? '〜' : /[‐‑–—−]/.test(unit) ? '-' : folded.length === 1 ? folded : unit;
    }).join('');

/** 1/20, 1月20日(水), 2027年1月20日 */
const DATE = '(?:(\\d{4})\\s*[年/]\\s*)?(?<!\\d)(\\d{1,2})\\s*(?:月|/)\\s*(\\d{1,2})(?!\\d)\\s*日?';
const NAMED = '(?:\\s*の?\\s*[(]?[日月火水木金土](?:曜日?|(?=[)]))[)]?)?';
/** 19:00, 19時, 夜7時半 */
const HALF = '(午前|午後|朝|夜|夕方|夕|昼)?の?\\s*';
const CLOCK = `${HALF}(?<!\\d)(\\d{1,2})(?::(\\d{2})(?!\\d)|\\s*時(?!間)\\s*(?:(半)|(\\d{1,2})\\s*分)?)`;
/** 7pm, 7:30 pm */
const CLOCK_12 = '(?<![\\d:])(\\d{1,2})(?::(\\d{2}))?\\s*([ap])\\.?m\\b\\.?';

function clock(half: string | undefined, h: string, m: string | undefined): string | null {
    let hour = Number(h);
    const minute = m === undefined ? 0 : m === '半' ? 30 : Number(m);
    if (/午後|夜|夕/.test(half ?? '') && hour < 12) {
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
    // The times first: the digits of "10:30-11:30" would be read as a day.
    const timed =
        take(new RegExp(`${CLOCK_12}\\s*(?:〜|-|to)\\s*${CLOCK_12}`, 'i'), (m) => {
            time = clock12(m[1]!, m[2], m[3]!);
            endTime = clock12(m[4]!, m[5], m[6]!);

            return time !== null && endTime !== null;
        }) ||
        take(new RegExp(CLOCK_12, 'i'), (m) => (time = clock12(m[1]!, m[2], m[3]!)) !== null) ||
        take(new RegExp(`${CLOCK}\\s*(?:〜|-|から)\\s*${CLOCK}(?:\\s*まで)?`), (m) => {
            time = clock(m[1], m[2]!, m[3] ?? m[4] ?? m[5]);
            // 午後1時〜3時 ends in the afternoon as well.
            endTime = clock(m[6] ?? (Number(m[7]) < 12 ? m[1] : undefined), m[7]!, m[8] ?? m[9] ?? m[10]);

            return time !== null && endTime !== null;
        }) ||
        take(new RegExp(`${CLOCK}(?:\\s*(?:〜|から)|[にの](?=\\s))?`), (m) => (time = clock(m[1], m[2]!, m[3] ?? m[4] ?? m[5])) !== null);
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
    // A repeated one is left as written: an entry is of its days alone, and one day read out of it would pass for all.
    if (!/毎[日週月年]|隔週|おき/.test(text)) {
        void (
            take(new RegExp(`${DATE}${NAMED}\\s*(?:〜|-|から)\\s*(?:(\\d{1,2})\\s*(?:月|/)\\s*)?(\\d{1,2})(?![\\d:時])\\s*日?${NAMED}(?:\\s*まで)?`), (m) => {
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
            take(/(今日|明日|あした|明後日|あさって)/, (m) => {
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

    return { start, end, time, endTime, title };
}
