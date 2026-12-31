import { realDay } from '../calendar/days.ts';
import { readTodo } from './read-todo.ts';

/**
 * What is brought from another app: pasted lines, or a table with headings, which nearly every app can export.
 * No app is read by its name: a table is known by the words over its columns, and the member can choose others.
 */

export interface Row {
    title: string;
    note: string | null;
    due: string | null;
    done: boolean;
    /** What the other app had it under. */
    list: string;
}

export interface Table {
    head: string[];
    rows: string[][];
    /** Whether the headings say something that is known here. If not, they may be the first to-do. */
    known: boolean;
}

export const PARTS = ['title', 'due', 'note', 'done', 'list'] as const;
/** The column of each, or -1 for none. */
export type Columns = Record<(typeof PARTS)[number], number>;

export const TITLE_MOST = 200;
export const NOTE_MOST = 2000;

/** The days the server takes (CalendarWindow). */
const [FIRST_DAY, LAST_DAY] = ['1900-01-01', '2199-12-31'];

/** In the order they are looked for: a table with both a "Title" and a "Content" has its note in the second. */
const HEADINGS: Record<keyof Columns, string[]> = {
    title: ['title', 'task name', 'card name', 'task', 'to-do', 'todo', 'name', 'subject', 'summary', 'content', 'タイトル', '件名', '題名', 'タスク名', 'カード名', 'タスク', 'todo名', 'やること', '項目', '名前', '内容'],
    due: ['due date', 'due', 'due on', 'date', 'deadline', 'end date', '期限日', '期限', '期日', '締め切り', '締切', '締切日', '日付'],
    note: ['notes', 'note', 'description', 'card description', 'content', 'comment', 'details', 'body', '備考', 'メモ', 'ノート', '説明', '詳細', '内容', 'コメント'],
    done: ['completed at', 'completion date', 'completed time', 'completed date', 'date completed', 'completed', 'done', 'due complete', 'status', 'complete', 'progress', '完了日', '完了日時', '完了', '済み', '済', '状態', 'ステータス', '進捗'],
    list: ['list name', 'list', 'section/column', 'section', 'project', 'project name', 'projects', 'リスト名', 'リスト', 'セクション', 'プロジェクト', 'プロジェクト名', '分類', 'カテゴリ'],
};
/** An export that has its headings and comments as rows of their own says so in one of these. */
const KINDS = ['type', 'kind'];
const NO_TASK = /^(section|note|comment|heading|meta)$/i;

/** Also of characters that take no room, which the server would refuse as nothing. */
const isBlank = (text: string): boolean => /^[\s\u00AD\u200B-\u200F\u2060\uFEFF\u3164]*$/.test(text);

const plain = (cell: string): string => cell.normalize('NFKC').trim().toLowerCase();

/** Japanese spreadsheets still write Shift_JIS. */
export function decode(bytes: ArrayBuffer): string {
    const [first, second] = new Uint8Array(bytes, 0, Math.min(2, bytes.byteLength));
    if ((first === 0xff && second === 0xfe) || (first === 0xfe && second === 0xff)) {
        return new TextDecoder(first === 0xff ? 'utf-16le' : 'utf-16be').decode(bytes);
    }
    try {
        return new TextDecoder('utf-8', { fatal: true }).decode(bytes);
    } catch {
        return new TextDecoder('shift_jis').decode(bytes);
    }
}

/** RFC 4180, with a tab or a semicolon in place of the comma where the text has them. */
function cells(text: string, separator: string): string[][] {
    const rows: string[][] = [];
    let row: string[] = [];
    let cell = '';
    let quoted = false;
    const endRow = () => {
        row.push(cell);
        if (row.some((one) => one.trim() !== '')) {
            rows.push(row);
        }
        [row, cell] = [[], ''];
    };
    for (let at = 0; at < text.length; at++) {
        const unit = text.charAt(at);
        if (quoted) {
            if (unit !== '"') {
                cell += unit;
            } else if (text.charAt(at + 1) === '"') {
                cell += '"';
                at++;
            } else {
                quoted = false;
            }
        } else if (unit === '"' && cell === '') {
            quoted = true;
        } else if (unit === separator) {
            row.push(cell);
            cell = '';
        } else if (unit === '\n') {
            endRow();
        } else {
            cell += unit;
        }
    }
    endRow();

    return rows;
}

/** null where the text is lines and no table. `named` as a table, its first row is the headings whatever they say. */
export function readTable(text: string, named = false): Table | null {
    const lines = text.replace(/^\uFEFF/, '').replace(/\r\n?/g, '\n');
    const found = [',', '\t', ';'].map((separator) => {
        const rows = cells(lines, separator);
        // Some exports open with lines about themselves.
        const at = rows.slice(0, 20).findIndex((row, i) => row.length > 1 && rows.slice(0, i).every((before) => before.length < row.length) && guess(row).title >= 0 && row.filter((cell) => Object.values(HEADINGS).some((words) => words.includes(plain(cell)))).length > 1);

        return { rows, at, width: rows[Math.max(at, 0)]?.length ?? 0 };
    });
    const best = found.filter(({ at }) => at >= 0).sort((a, b) => b.width - a.width)[0] ?? (named && found.some(({ width }) => width > 1) ? found.map((one) => ({ ...one, at: 0 })).sort((a, b) => b.width - a.width)[0] : undefined);

    return best === undefined || best.rows.length === 0 ? null : { head: best.rows[best.at]!.map((cell) => cell.trim()), rows: best.rows.slice(best.at + 1), known: found.some(({ at }) => at >= 0) };
}

export function guess(head: string[]): Columns {
    const words = head.map(plain);
    const taken = new Set<number>();
    const columns = Object.fromEntries(
        PARTS.map((part) => {
            const at = HEADINGS[part].map((word) => words.findIndex((one, i) => one === word && !taken.has(i))).find((i) => i >= 0) ?? -1;
            taken.add(at);

            return [part, at];
        }),
    ) as Columns;

    return columns;
}

const MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];
const month = (name: string): number => MONTHS.indexOf(name.slice(0, 3).toLowerCase()) + 1;
const SLASHED = /^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})(?!\d)/;

/** Whether 3/4/2027 is the third of April: one day over 12 in the column tells. A dot is never the American way. */
const dayFirst = (values: string[]): boolean => values.some((value) => Number(SLASHED.exec(value)?.[1] ?? 0) > 12 || /^\d{1,2}\.\d{1,2}\.\d{4}/.test(value));

/** null for what names no single day, such as "every Monday". `siteDay` tells the day of an instant. */
function readDay(value: string, ofDayFirst: boolean, today: string, siteDay: (iso: string) => string | null): string | null {
    const text = value.normalize('NFKC').trim();
    // From one day to another.
    if (/→|->|〜|~|–|—|から|\s(?:-|to)\s/.test(text)) {
        return null;
    }
    const instant = /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?)\s*(?:(Z|UTC)|([+-]\d{2}):?(\d{2}))$/i.exec(text);
    if (instant !== null) {
        const at = new Date(`${instant[1]}T${instant[2]}${instant[4] === undefined ? 'Z' : `${instant[4]}:${instant[5]}`}`);

        return Number.isNaN(at.getTime()) ? null : siteDay(at.toISOString());
    }
    const ymd = /^(\d{4})\s*[-/.年]\s*(\d{1,2})\s*[-/.月]\s*(\d{1,2})(?!\d)/.exec(text);
    if (ymd !== null) {
        return realDay(Number(ymd[1]), Number(ymd[2]), Number(ymd[3]));
    }
    const slashed = SLASHED.exec(text);
    if (slashed !== null) {
        const [a, b] = [Number(slashed[1]), Number(slashed[2])];

        return realDay(Number(slashed[3]), ofDayFirst ? b : a, ofDayFirst ? a : b);
    }
    const monthFirst = /^(?:[a-z]{3,9},?\s+)?([a-z]{3,9})\.?\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})/i.exec(text);
    if (monthFirst !== null && month(monthFirst[1]!) > 0) {
        return realDay(Number(monthFirst[3]), month(monthFirst[1]!), Number(monthFirst[2]));
    }
    const monthSecond = /^(?:[a-z]{3,9},?\s+)?(\d{1,2})\s+([a-z]{3,9})\.?,?\s+(\d{4})/i.exec(text);
    if (monthSecond !== null && month(monthSecond[2]!) > 0) {
        return realDay(Number(monthSecond[3]), month(monthSecond[2]!), Number(monthSecond[1]));
    }
    const said = readTodo(text, today);

    return said.title === '' ? said.due : null;
}

/** A state in a word, or the time it was done at. */
const isDone = (value: string): boolean => {
    const text = value.normalize('NFKC').replace(/\uFE0F/g, '').trim();

    return /^(done|completed?|closed|finished|resolved|true|yes|x|[12]|100%|[✓✔✅☑☒○◯〇レ]|完了|はい|(?!未).*済み?)$/iu.test(text) || /^\d{4}[-/.年]|^\d{1,2}[/.-]\d{1,2}[/.-]\d{2}|^(?=.*\b\d{4}\b)(?=.*\b(?:jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec))/i.test(text);
};

/** By whole characters, as the server counts them: half an emoji is no text to send. */
function cut(text: string, most: number): string {
    const units = Array.from(text);

    return units.length > most ? `${units.slice(0, most - 1).join('')}…` : text;
}

/** Cut to what a to-do holds. A title too long to hold is kept whole in the note. */
function held(title: string, notes: string[]): Pick<Row, 'title' | 'note'> {
    const long = Array.from(title).length > TITLE_MOST;
    const note = [...(long ? [title] : []), ...notes].map((one) => one.trim()).filter((one) => one !== '').join('\n');

    return { title: cut(title, TITLE_MOST), note: note === '' ? null : cut(note, NOTE_MOST) };
}

export function rowsOf(table: Table, columns: Columns, today: string, siteDay: (iso: string) => string | null): Row[] {
    const kind = table.head.findIndex((cell) => KINDS.includes(plain(cell)));
    const cell = (row: string[], part: keyof Columns): string => (row[columns[part]] ?? '').trim();
    const ofDayFirst = dayFirst(table.rows.map((row) => cell(row, 'due')));

    return table.rows
        .filter((row) => !isBlank(cell(row, 'title')) && (kind < 0 || !NO_TASK.test((row[kind] ?? '').trim())))
        .map((row) => {
            const said = cell(row, 'due');
            const day = readDay(said, ofDayFirst, today, siteDay);
            const due = day !== null && day >= FIRST_DAY && day <= LAST_DAY ? day : null;

            // A day it cannot read, such as one that comes back every week, is not lost.
            return { ...held(cell(row, 'title').replace(/\s+/g, ' '), [due === null ? said : '', cell(row, 'note')]), due, done: isDone(cell(row, 'done')), list: cell(row, 'list') };
        });
}

/** "- [x] ", "☑", "・", "1. " and the like in front of a line. */
const BULLET = /^\s*(?:(?:[-*+•●○◦・◯]|\d{1,3}[.)](?=\s))\s*)?(?:(\[[ xX]?\]|[☐☑☒□■✓✔✅⬜])\s*)?/u;

/** `days` is whether a day is read out of them, which a plain list has no place for. */
export function linesOf(text: string, today: string, days = true): Row[] {
    return text
        .replace(/^\uFEFF/, '')
        .split(/\r\n?|\n/)
        .flatMap((line) => {
            const [front, box] = BULLET.exec(line) ?? ['', undefined];
            const said = line.slice(front.length);
            const { title, due } = days ? readTodo(said, today) : { title: said.trim(), due: null };

            return isBlank(title) ? [] : [{ ...held(title, []), due, done: box !== undefined && /[xX☑☒■✓✔✅]/u.test(box), list: '' }];
        });
}
