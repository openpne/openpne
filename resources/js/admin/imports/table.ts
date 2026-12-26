import { baseName, type Entry } from './archive.ts';
import { groupBy } from './group-by.ts';
import type { Conversation, SourceFile, SourceMessage } from './types.ts';

/*
 * A CSV with a heading, for a service with no reader of its own: whatever its export looks like, a spreadsheet or an AI turns
 * it into these columns.
 */

const COLUMNS = {
    at: ['date', 'datetime', 'time', 'timestamp', 'created_at', 'sent_at', '日時', '日付', '送信日時', '投稿日時'],
    name: ['name', 'author', 'sender', 'user', 'from', '名前', '送信者', '投稿者', '発言者', '差出人'],
    body: ['text', 'body', 'message', 'content', '本文', '内容', 'メッセージ', 'トーク内容'],
    room: ['conversation', 'channel', 'room', 'group', '会話', 'グループ', 'ルーム', 'チャンネル', 'トークルーム'],
    id: ['id', 'message_id', 'メッセージID'],
    replyTo: ['reply_to', 'in_reply_to', '返信先'],
    files: ['files', 'file', 'photos', 'attachments', 'ファイル', '写真', '添付ファイル'],
} as const;

type Column = keyof typeof COLUMNS;

/** Null where the first line does not name a date, a name and a text. */
function columnsOf(heading: string[]): Partial<Record<Column, number>> | null {
    const names = heading.map((name) => name.trim().toLowerCase());
    const at = Object.fromEntries(
        Object.entries(COLUMNS).flatMap(([column, words]) => {
            const index = names.findIndex((name) => words.some((word) => word.toLowerCase() === name));

            return index < 0 ? [] : [[column, index]];
        }),
    ) as Partial<Record<Column, number>>;

    return at.at === undefined || at.name === undefined || at.body === undefined ? null : at;
}

export const isTable = (text: string): boolean => columnsOf(parseCsv(text.slice(0, 4000))[0] ?? []) !== null;

export function readTable(text: string, fileName: string, entries: Entry[]): Conversation[] {
    const [heading = [], ...rows] = parseCsv(text);
    const columns = columnsOf(heading)!;
    const cell = (row: string[], column: Column): string => (columns[column] === undefined ? '' : (row[columns[column]] ?? ''));
    const title = fileName.replace(/\.(csv|tsv|txt)$/i, '');
    const held = new Map(entries.map((entry) => [baseName(entry.path), entry]));

    return [...groupBy(rows, (row) => cell(row, 'room').trim() || title)].map(([room, said]) => {
        const messages: SourceMessage[] = [];
        const same = new Map<string, number>();
        let notices = 0;
        let lost = 0;
        for (const row of said) {
            const at = instant(cell(row, 'at'));
            const name = cell(row, 'name').trim();
            const body = cell(row, 'body').replace(/\r\n?/g, '\n').trimEnd();
            const named = cell(row, 'files').split(/[;\n]/).map((file) => file.trim()).filter(Boolean);
            if (at === null || name === '' || (body.trim() === '' && named.length === 0)) {
                notices++;
                continue;
            }
            const files = named.flatMap((file): SourceFile[] => {
                const entry = held.get(baseName(file));

                return entry ? [{ name: baseName(entry.path), size: entry.size, read: entry.read }] : [];
            });
            const missing = named.filter((file) => !held.has(baseName(file))).map((file) => `[${file}]`);
            lost += missing.length;
            const words = `${at}\n${name}\n${body}`.slice(0, 450);
            const nth = same.get(words) ?? 0;
            same.set(words, nth + 1);
            messages.push({
                key: cell(row, 'id').trim() || `${words}\n${nth}`,
                at,
                author: { key: `${title}\n${name}`.slice(0, 500), name: name.slice(0, 255) },
                body: [body, ...missing].filter(Boolean).join('\n'),
                ...(cell(row, 'replyTo').trim() !== '' && { replyTo: cell(row, 'replyTo').trim() }),
                files,
            });
        }
        // A stable sort: rows of one time stay as the table has them.
        const time = ({ at }: SourceMessage) => Date.parse(at);
        messages.sort((a, b) => time(a) - time(b));

        return { source: 'table', key: `${title}\n${room}`.slice(0, 500), name: room, reach: 'open', messages, left: { ...(notices > 0 && { notices }), ...(lost > 0 && { files: lost }) } };
    });
}

/** `2026/1/4 21:41`, `2026-01-04T21:41:05+09:00`, `2026年1月4日 21時41分`; null for anything else. */
function instant(text: string): string | null {
    const found = /^\s*(\d{4})[-/.年]\s?(\d{1,2})[-/.月]\s?(\d{1,2})日?(?:[T\s]+(\d{1,2})[:時](\d{1,2})分?(?::?(\d{1,2})(?:\.\d+)?秒?)?\s*(Z|[+-]\d{2}:?\d{2})?)?\s*$/.exec(text);
    if (!found) {
        return null;
    }
    const [, year, month, day, hour = '0', minute = '0', second = '0', zone = ''] = found;
    const two = (number: string) => number.padStart(2, '0');
    const at = `${year}-${two(month!)}-${two(day!)}T${two(hour)}:${two(minute)}:${two(second)}`;
    const read = new Date(`${at}Z`);

    return Number.isNaN(read.getTime()) || read.toISOString().slice(0, 19) !== at ? null : at + zone;
}

/** RFC 4180, or the same with tabs where the first line has them. */
export function parseCsv(text: string): string[][] {
    const first = text.slice(0, text.search(/[\r\n]|$/));
    const between = first.includes('\t') && !first.includes(',') ? '\t' : ',';
    const rows: string[][] = [];
    let row: string[] = [];
    let cell = '';
    let within = false;
    for (let at = 0; at < text.length; at++) {
        const char = text[at]!;
        if (within) {
            if (char !== '"') {
                cell += char;
            } else if (text[at + 1] === '"') {
                cell += '"';
                at++;
            } else {
                within = false;
            }
        } else if (char === '"' && cell === '') {
            within = true;
        } else if (char === between) {
            row.push(cell);
            cell = '';
        } else if (char === '\n' || char === '\r') {
            if (char === '\r' && text[at + 1] === '\n') {
                at++;
            }
            rows.push([...row, cell]);
            row = [];
            cell = '';
        } else {
            cell += char;
        }
    }
    if (cell !== '' || row.length > 0) {
        rows.push([...row, cell]);
    }

    return rows.filter((cells) => cells.some((each) => each !== ''));
}
