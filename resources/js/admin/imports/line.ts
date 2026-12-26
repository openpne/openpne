import { groupBy } from './group-by.ts';
import type { Conversation, SourceMessage } from './types.ts';

/*
 * The text LINE writes from a talk's menu. The phone's has a heading and tabs:
 *
 *   [LINE] ご近所の会のトーク履歴
 *   保存日時：2026/01/05 21:03
 *
 *   2026/01/04(日)
 *   21:41<TAB>花子<TAB>"二行の
 *   本文"
 *
 * and the computer's has spaces in their place (`2026.01.04 日曜日`, `21:41 花子 本文`). Newer phones leave the quotes out.
 */

const HEADING = /^\[LINE\]\s*(.+)$/;
const DAY = /^(\d{4})[/.-](\d{1,2})[/.-](\d{1,2})\s*(?:[(（][^()（）]{1,12}[)）]|\p{L}+)$/u;
const ENGLISH_DAY = /^(?:Sun|Mon|Tue|Wed|Thu|Fri|Sat)[a-z]*,\s*(\d{1,2})\/(\d{1,2})\/(\d{4})$/;
const TIME = /^(午前|午後|AM|PM)?\s?(\d{1,2}):(\d{2})(?:\s?(AM|PM))?([\t ])(.*)$/i;
/** What LINE says itself, which the computer's text does not tell from a member's words. */
const NOTICE =
    /(メッセージの送信を取り消しました|グループに参加しました|グループを退会しました|グループに招待しました|グループから退会させました|をグループに追加しました|トークルームを退出しました|アルバムを削除しました|グループ名を.*変更しました|グループのプロフィール画像を変更しました|unsent a message\.?|joined the group\.?|left the group\.?|invited .+ to the group\.?|added .+ to the group\.?)$/;
/** Stands in the text for what the text does not hold. */
const PICTURE = /^(?:\[(?:写真|画像|動画|Photo|Video)\]|写真|画像|動画)$/;

interface Said {
    day: string;
    time: string;
    /** Null where the line has no tabs to tell the name by. */
    name: string | null;
    text: string;
}

export function isLine(text: string): boolean {
    const lines = text.slice(0, 4000).split(/\r?\n/).filter((line) => line.trim() !== '');

    return HEADING.test(lines[0] ?? '') || (dayOf(lines[0] ?? '', true) !== null && TIME.test(lines[1] ?? ''));
}

export function readLine(text: string, fileName: string): Conversation {
    const lines = text.split(/\r\n|\r|\n/);
    const heading = HEADING.exec(lines.find((line) => line.trim() !== '') ?? '')?.[1]?.trim();
    const title = titleOf(heading, fileName);
    const { said, notices } = gather(lines);
    const nameOf = spacedNames(said);

    const messages: SourceMessage[] = [];
    const inMinute = new Map<string, number>();
    const same = new Map<string, number>();
    let left = 0;
    let silent = notices;
    for (const { day, time, name: tabbed, text: rest } of said) {
        const [name, body] = tabbed === null ? nameOf(rest) : [tabbed.trim(), unquoted(rest)];
        if (name === '' || body.trim() === '') {
            silent++;
            continue;
        }
        left += PICTURE.test(body) ? 1 : 0;
        // LINE gives the minute alone; the seconds keep what was said in one minute in order.
        const minute = `${day}T${time}`;
        const second = inMinute.get(minute) ?? 0;
        inMinute.set(minute, second + 1);
        // Without the name: LINE writes everybody under the name they have on the day of the export.
        const words = `${minute}\n${body}`;
        const nth = same.get(words) ?? 0;
        same.set(words, nth + 1);
        messages.push({
            key: `${minute}\n${nth}\n${body.slice(0, 400)}`,
            at: `${minute}:${String(Math.min(second, 59)).padStart(2, '0')}`,
            author: { key: `${title.name}\n${name}`.slice(0, 500), name: name.slice(0, 255) },
            body,
            files: [],
        });
    }

    return {
        source: 'line',
        key: title.name,
        name: title.name,
        reach: title.direct ? 'direct' : 'open',
        messages,
        left: { ...(left > 0 && { pictures: left }), ...(silent > 0 && { notices: silent }) },
    };
}

function titleOf(heading: string | undefined, fileName: string): { name: string; direct: boolean } {
    const from = heading ?? fileName.replace(/\.txt$/i, '').replace(/^\[LINE\]\s*/, '');
    const english = /^Chat history (with|in) (.+)$/.exec(from);
    if (english) {
        return { name: english[2]!, direct: english[1] === 'with' };
    }
    const japanese = /^(.+?)(との|の)トーク(?:履歴)?$/.exec(from);

    return japanese ? { name: japanese[1]!, direct: japanese[2] === 'との' } : { name: from, direct: false };
}

function dayOf(line: string, monthFirst: boolean): string | null {
    const found = DAY.exec(line);
    if (found) {
        return dayString(found[1]!, found[2]!, found[3]!);
    }
    const english = ENGLISH_DAY.exec(line);
    if (!english) {
        return null;
    }

    return monthFirst ? dayString(english[3]!, english[1]!, english[2]!) : dayString(english[3]!, english[2]!, english[1]!);
}

function dayString(year: string, month: string, day: string): string | null {
    const at = new Date(Date.UTC(Number(year), Number(month) - 1, Number(day)));

    return at.getUTCMonth() === Number(month) - 1 && at.getUTCDate() === Number(day) ? at.toISOString().slice(0, 10) : null;
}

function gather(lines: string[]): { said: Said[]; notices: number } {
    const monthFirst = !lines.some((line) => Number(ENGLISH_DAY.exec(line)?.[1] ?? 0) > 12);
    const said: Said[] = [];
    let notices = 0;
    let day: string | null = null;
    let last: Said | null = null;
    for (let at = 0; at < lines.length; at++) {
        const line = lines[at]!;
        const next = dayOf(line.trim(), monthFirst);
        if (next !== null) {
            day = next;
            last = null;
            continue;
        }
        const found = day === null ? null : TIME.exec(line);
        if (!found || Number(found[2]) > 23 || Number(found[3]) > 59) {
            if (last !== null) {
                last.text += `\n${line}`;
            }
            continue;
        }
        const time = timeOf(found[2]!, found[3]!, found[1] ?? found[4]);
        const rest = found[6]!;
        if (NOTICE.test(rest)) {
            notices++;
            last = null;
            continue;
        }
        const tab = found[5] === '\t' ? rest.indexOf('\t') : -1;
        if (found[5] === '\t' && tab < 0) {
            notices++;
            last = null;
            continue;
        }
        last = tab < 0 ? { day: day!, time, name: null, text: rest } : { day: day!, time, name: rest.slice(0, tab), text: rest.slice(tab + 1) };
        said.push(last);
        if (tab >= 0 && last.text.startsWith('"')) {
            at = quoted(lines, at, last);
        }
    }
    for (const each of said) {
        each.text = each.text.trimEnd();
    }

    return { said, notices };
}

/** Takes the lines up to the closing quote, whatever they look like; without one the mark was the writer's own. */
function quoted(lines: string[], at: number, message: Said): number {
    const closes = (text: string) => /(^|[^"])"(?:"")*$/.test(text);
    if (message.text.length > 1 && closes(message.text.slice(1))) {
        return at;
    }
    const taken = [message.text];
    for (let next = at + 1; next < lines.length && next < at + 2000; next++) {
        taken.push(lines[next]!);
        if (closes(lines[next]!)) {
            message.text = taken.join('\n');

            return next;
        }
    }

    return at;
}

/** Only a text of several lines is put in quotes: `"はい"` on one line is what was typed. */
function unquoted(text: string): string {
    return text.length > 2 && text.includes('\n') && text.startsWith('"') && text.endsWith('"') ? text.slice(1, -1).replaceAll('""', '"') : text;
}

function timeOf(hour: string, minute: string, half: string | undefined): string {
    let hours = Number(hour);
    if (half !== undefined && /午後|pm/i.test(half) && hours < 12) {
        hours += 12;
    }
    if (half !== undefined && /午前|am/i.test(half) && hours === 12) {
        hours = 0;
    }

    return `${String(hours).padStart(2, '0')}:${minute}`;
}

/**
 * `21:41 山田 太郎 こんばんは` does not say where the name ends. A word that follows every time belongs to the name, and
 * one line alone is no proof of it.
 */
function spacedNames(said: Said[]): (text: string) => [string, string] {
    const firsts = said.filter(({ name }) => name === null).map(({ text }) => text.split('\n', 1)[0]!.split(' '));
    const names = new Map<string, number>();

    const grow = (words: string[][], length: number): number => {
        const next = words[0]![length];
        const same = words.length > 2 && next !== undefined && next !== '' && words.every((line) => line[length] === next && line.length > length + 1);

        return same && length < 6 ? grow(words, length + 1) : length;
    };
    for (const [first, lines] of groupBy(firsts, (words) => words[0]!)) {
        names.set(first, grow(lines, 1));
    }

    return (text) => {
        const words = text.split(' ');
        const length = names.get(words[0]!.split('\n', 1)[0]!) ?? 1;

        return [words.slice(0, length).join(' '), words.slice(length).join(' ')];
    };
}
